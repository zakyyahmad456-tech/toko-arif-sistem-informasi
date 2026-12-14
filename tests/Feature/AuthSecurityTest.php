<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminOnly;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    private array $bootstrapLockEvents = [];

    private function mockMysqlBootstrapConnection(bool $lockAcquired = true, bool $lockReleased = true): void
    {
        $this->bootstrapLockEvents = [];
        $events = &$this->bootstrapLockEvents;

        $connection = \Mockery::mock(DB::connection())->makePartial();
        $connection->shouldReceive('getDriverName')->once()->andReturn('mysql');
        $connection->shouldReceive('selectOne')
            ->once()
            ->withArgs(fn (string $query, array $bindings): bool => str_contains($query, 'GET_LOCK')
                && ($bindings[1] ?? null) === 10)
            ->andReturnUsing(function (string $query, array $bindings) use (&$events, $lockAcquired) {
                $events[] = ['acquire', $bindings[0], $bindings[1]];

                return (object) ['lock_acquired' => $lockAcquired ? 1 : 0];
            });

        if ($lockAcquired) {
            $connection->shouldReceive('selectOne')
                ->once()
                ->withArgs(fn (string $query, array $bindings): bool => str_contains($query, 'RELEASE_LOCK'))
                ->andReturnUsing(function (string $query, array $bindings) use (&$events, $lockReleased) {
                    $events[] = ['release', $bindings[0]];

                    return (object) ['lock_released' => $lockReleased ? 1 : 0];
                });
        }

        DB::partialMock()->shouldReceive('connection')->andReturn($connection);
    }

    public function test_valid_and_invalid_login_attempts_are_handled_safely(): void
    {
        $password = 'Existing-Password-123';
        $user = User::factory()->create([
            'email' => 'login@example.test',
            'password' => $password,
        ]);

        $this->from('/login')->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertRedirect('/login')->assertSessionHasErrors('email');

        $this->post('/login', [
            'email' => $user->email,
            'password' => $password,
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_repeated_login_attempts_are_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from('/login')->post('/login', [
                'email' => 'missing@example.test',
                'password' => 'wrong-password',
            ])->assertRedirect('/login');
        }

        $this->post('/login', [
            'email' => 'missing@example.test',
            'password' => 'wrong-password',
        ])->assertTooManyRequests();
    }

    public function test_seeding_creates_no_default_users_and_preserves_existing_accounts(): void
    {
        $seeder = new DatabaseSeeder;
        $seeder->run();
        $this->assertDatabaseCount('users', 0);

        $admin = User::factory()->create([
            'name' => 'Existing Admin',
            'email' => 'admin@example.test',
            'role' => 'admin',
            'password' => 'Existing-Admin-Password-123',
        ]);
        $cashier = User::factory()->create([
            'name' => 'Existing Cashier',
            'email' => 'cashier@example.test',
            'role' => 'kasir',
            'password' => 'Existing-Cashier-Password-123',
        ]);
        $adminPasswordHash = $admin->password;
        $cashierPasswordHash = $cashier->password;

        $seeder->run();
        $seeder->run();

        $this->assertSame($adminPasswordHash, $admin->fresh()->password);
        $this->assertSame($cashierPasswordHash, $cashier->fresh()->password);
        $this->assertSame('admin', $admin->fresh()->role);
        $this->assertSame('kasir', $cashier->fresh()->role);

        $this->from('/login')->post('/login', [
            'email' => $admin->email,
            'password' => 'Existing-Admin-Password-123',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($admin);

        $this->post('/logout');
        $this->from('/login')->post('/login', [
            'email' => $cashier->email,
            'password' => 'Existing-Cashier-Password-123',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($cashier);
    }

    public function test_bootstrap_command_creates_an_admin_without_echoing_password(): void
    {
        $password = 'New-Admin-Password-123';

        $this->artisan('app:bootstrap-admin')
            ->expectsQuestion('Admin name', 'New Admin')
            ->expectsQuestion('Admin email', 'NEW-ADMIN@example.test')
            ->expectsQuestion('Admin password (minimum 12 characters)', $password)
            ->expectsQuestion('Confirm admin password', $password)
            ->expectsOutputToContain('Admin account created.')
            ->doesntExpectOutputToContain($password)
            ->assertExitCode(0);

        $admin = User::where('email', 'new-admin@example.test')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertTrue(Hash::check($password, $admin->password));
        $this->assertCount(0, $this->bootstrapLockEvents);
    }

    public function test_bootstrap_does_not_create_an_admin_when_the_lock_is_unavailable(): void
    {
        $this->mockMysqlBootstrapConnection(lockAcquired: false);
        $password = 'New-Admin-Password-123';

        $this->artisan('app:bootstrap-admin')
            ->expectsQuestion('Admin name', 'New Admin')
            ->expectsQuestion('Admin email', 'NEW-ADMIN@example.test')
            ->expectsQuestion('Admin password (minimum 12 characters)', $password)
            ->expectsQuestion('Confirm admin password', $password)
            ->expectsOutputToContain('Unable to acquire the bootstrap lock. No account was changed.')
            ->doesntExpectOutputToContain($password)
            ->assertExitCode(1);

        $this->assertSame(0, User::count());
        $this->assertSame('acquire', $this->bootstrapLockEvents[0][0]);
        $this->assertCount(1, $this->bootstrapLockEvents);
    }

    public function test_bootstrap_releases_the_mysql_lock_even_when_release_fails(): void
    {
        $this->mockMysqlBootstrapConnection(lockReleased: false);
        $password = 'New-Admin-Password-123';

        $this->artisan('app:bootstrap-admin')
            ->expectsQuestion('Admin name', 'New Admin')
            ->expectsQuestion('Admin email', 'NEW-ADMIN@example.test')
            ->expectsQuestion('Admin password (minimum 12 characters)', $password)
            ->expectsQuestion('Confirm admin password', $password)
            ->expectsOutputToContain('The bootstrap lock could not be confirmed as released.')
            ->assertExitCode(1);

        $this->assertSame('admin', User::where('email', 'new-admin@example.test')->value('role'));
        $this->assertSame(['acquire', 'release'], array_column($this->bootstrapLockEvents, 0));
    }

    public function test_bootstrap_rejects_a_duplicate_email(): void
    {
        User::factory()->create([
            'email' => 'duplicate@example.test',
            'role' => 'kasir',
        ]);
        $password = 'New-Admin-Password-123';

        $this->artisan('app:bootstrap-admin')
            ->expectsQuestion('Admin name', 'New Admin')
            ->expectsQuestion('Admin email', 'DUPLICATE@example.test')
            ->expectsQuestion('Admin password (minimum 12 characters)', $password)
            ->expectsQuestion('Confirm admin password', $password)
            ->expectsOutputToContain('has already been taken')
            ->assertExitCode(1);

        $this->assertSame(1, User::count());
        $this->assertSame('kasir', User::where('email', 'duplicate@example.test')->value('role'));
    }

    public function test_bootstrap_rejects_a_password_shorter_than_twelve_characters(): void
    {
        $this->artisan('app:bootstrap-admin')
            ->expectsQuestion('Admin name', 'New Admin')
            ->expectsQuestion('Admin email', 'new-admin@example.test')
            ->expectsQuestion('Admin password (minimum 12 characters)', 'short-pass')
            ->expectsQuestion('Confirm admin password', 'short-pass')
            ->expectsOutputToContain('at least 12 characters')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_bootstrap_uses_and_releases_the_mysql_named_lock(): void
    {
        $this->mockMysqlBootstrapConnection();
        $password = 'New-Admin-Password-123';

        $this->artisan('app:bootstrap-admin')
            ->expectsQuestion('Admin name', 'New Admin')
            ->expectsQuestion('Admin email', 'NEW-ADMIN@example.test')
            ->expectsQuestion('Admin password (minimum 12 characters)', $password)
            ->expectsQuestion('Confirm admin password', $password)
            ->expectsOutputToContain('Admin account created.')
            ->assertExitCode(0);

        $admin = User::where('email', 'new-admin@example.test')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertSame(['acquire', 'release'], array_column($this->bootstrapLockEvents, 0));
        $this->assertSame($this->bootstrapLockEvents[0][1], $this->bootstrapLockEvents[1][1]);
        $this->assertSame(10, $this->bootstrapLockEvents[0][2]);
    }

    public function test_bootstrap_command_refuses_to_change_an_existing_admin(): void
    {
        $admin = User::factory()->create([
            'email' => 'existing-admin@example.test',
            'role' => 'admin',
            'password' => 'Existing-Admin-Password-123',
        ]);
        $originalHash = $admin->password;

        $this->artisan('app:bootstrap-admin')
            ->expectsOutputToContain('Admin bootstrap is unavailable because an admin already exists.')
            ->assertExitCode(1);

        $this->assertSame($originalHash, $admin->fresh()->password);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_last_admin_cannot_be_demoted_or_deleted(): void
    {
        $admin = User::factory()->create([
            'email' => 'last-admin@example.test',
            'role' => 'admin',
            'password' => 'Existing-Admin-Password-123',
        ]);

        $this->actingAs($admin)->put(route('users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => 'kasir',
        ])->assertSessionHasErrors('role');

        $this->assertSame('admin', $admin->fresh()->role);

        $cashier = User::factory()->create([
            'email' => 'guard-test-cashier@example.test',
            'role' => 'kasir',
        ]);

        $this->withoutMiddleware(AdminOnly::class)
            ->actingAs($cashier)
            ->delete(route('users.destroy', $admin))
            ->assertSessionHas('error', 'Admin terakhir tidak dapat dihapus.');

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
            'role' => 'admin',
        ]);
    }
}
