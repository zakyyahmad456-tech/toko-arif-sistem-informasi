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

    private bool $bootstrapLockUnavailable = false;

    protected function setUp(): void
    {
        parent::setUp();

        // SQLite does not provide MySQL advisory locks; these functions only exercise command flow.
        $events = &$this->bootstrapLockEvents;
        $unavailable = &$this->bootstrapLockUnavailable;
        $locks = [];
        $pdo = DB::connection()->getPdo();

        $pdo->sqliteCreateFunction('GET_LOCK', function ($name, $timeout) use (&$events, &$locks, &$unavailable) {
            $events[] = ['acquire', (string) $name, (int) $timeout];

            if ($unavailable || isset($locks[$name])) {
                return 0;
            }

            $locks[$name] = true;

            return 1;
        }, 2);

        $pdo->sqliteCreateFunction('RELEASE_LOCK', function ($name) use (&$events, &$locks) {
            $events[] = ['release', (string) $name];

            if (! isset($locks[$name])) {
                return 0;
            }

            unset($locks[$name]);

            return 1;
        }, 1);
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
        $this->assertSame('acquire', $this->bootstrapLockEvents[0][0]);
        $this->assertSame('release', $this->bootstrapLockEvents[1][0]);
        $this->assertSame($this->bootstrapLockEvents[0][1], $this->bootstrapLockEvents[1][1]);
        $this->assertSame(10, $this->bootstrapLockEvents[0][2]);
    }

    public function test_bootstrap_does_not_create_an_admin_when_the_lock_is_unavailable(): void
    {
        $this->bootstrapLockUnavailable = true;
        $password = 'New-Admin-Password-123';

        $this->artisan('app:bootstrap-admin')
            ->expectsQuestion('Admin name', 'New Admin')
            ->expectsQuestion('Admin email', 'NEW-ADMIN@example.test')
            ->expectsQuestion('Admin password (minimum 12 characters)', $password)
            ->expectsQuestion('Confirm admin password', $password)
            ->expectsOutputToContain('Unable to acquire the bootstrap lock. No account was changed.')
            ->doesntExpectOutputToContain($password)
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
        $this->assertSame('acquire', $this->bootstrapLockEvents[0][0]);
        $this->assertCount(1, $this->bootstrapLockEvents);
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
