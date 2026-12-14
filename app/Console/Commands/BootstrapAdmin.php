<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class BootstrapAdmin extends Command
{
    protected $signature = 'app:bootstrap-admin';

    protected $description = 'Create the first administrator using interactive prompts';

    public function handle(): int
    {
        if (User::where('role', 'admin')->exists()) {
            $this->error('Admin bootstrap is unavailable because an admin already exists.');

            return self::FAILURE;
        }

        $name = trim((string) $this->ask('Admin name'));
        $email = mb_strtolower(trim((string) $this->ask('Admin email')));
        $password = $this->secret('Admin password (minimum 12 characters)');
        $passwordConfirmation = $this->secret('Confirm admin password');

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $usesNamedLock = in_array($driver, ['mysql', 'mariadb'], true);

        if (! $usesNamedLock && $driver !== 'sqlite') {
            $this->error('Admin bootstrap is supported only with MySQL, MariaDB or SQLite.');

            return self::FAILURE;
        }

        $lockName = '';
        if ($usesNamedLock) {
            $lockName = 'toko_arif_bootstrap_'.substr(hash('sha256', $connection->getDatabaseName()), 0, 32);

            try {
                $lock = $connection->selectOne(
                    'SELECT GET_LOCK(?, ?) AS lock_acquired',
                    [$lockName, 10],
                );
            } catch (QueryException) {
                $this->error('Unable to acquire the bootstrap lock. No account was changed.');

                return self::FAILURE;
            }

            if ((int) ($lock->lock_acquired ?? 0) !== 1) {
                $this->error('Unable to acquire the bootstrap lock. No account was changed.');

                return self::FAILURE;
            }
        }

        $created = false;
        $creationFailed = false;
        $releaseFailed = false;

        try {
            // SQLite has no advisory lock; its single-writer transaction and this recheck prevent duplicate admins.
            $created = $connection->transaction(function () use ($name, $email, $password) {
                if (User::where('role', 'admin')->exists() || User::where('email', $email)->exists()) {
                    return false;
                }

                User::create([
                    'name' => $name,
                    'email' => $email,
                    'role' => 'admin',
                    'password' => $password,
                ]);

                return true;
            });
        } catch (\PDOException) {
            $creationFailed = true;
        } finally {
            if ($usesNamedLock) {
                try {
                    $release = $connection->selectOne(
                        'SELECT RELEASE_LOCK(?) AS lock_released',
                        [$lockName],
                    );
                    $releaseFailed = (int) ($release->lock_released ?? 0) !== 1;
                } catch (QueryException) {
                    $releaseFailed = true;
                }
            }
        }

        if ($creationFailed) {
            $this->error('Admin creation failed because the database rejected the request. No credentials were displayed.');

            return self::FAILURE;
        }

        if ($releaseFailed) {
            $this->error('The bootstrap lock could not be confirmed as released. Verify the admin account before retrying.');

            return self::FAILURE;
        }

        if (! $created) {
            $this->error('Admin creation was stopped because an admin or account with that email already exists.');

            return self::FAILURE;
        }

        $this->info('Admin account created.');

        return self::SUCCESS;
    }
}
