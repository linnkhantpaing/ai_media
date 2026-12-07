<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Creates the second administrator account. The password is never stored in the code: it is read
 * from ADMIN_ZIN_PASSWORD in .env (no typing), or asked for (hidden) when that is not set.
 *
 *   php artisan db:seed --class=AdminZinSeeder            (local)
 *   php artisan db:seed --class=AdminZinSeeder --force    (server)
 *
 * Remove ADMIN_ZIN_PASSWORD from .env after the account is created.
 */
class AdminZinSeeder extends Seeder
{
    private const NAME = 'Admin Zin';

    private const EMAIL = 'adminzin@gmail.com';

    public function run(): void
    {
        if (! $this->command) {
            throw new RuntimeException('Run this seeder in a terminal so the password can be typed in.');
        }
        $existing = User::where('email', self::EMAIL)->first();
        if ($existing) {
            $this->command->warn($existing->is_admin
                ? self::EMAIL.' is already an administrator. Nothing changed.'
                : self::EMAIL.' belongs to a customer account. Nothing changed.');

            return;
        }
        $fromEnv = (string) env('ADMIN_ZIN_PASSWORD', '');
        $password = $fromEnv !== '' ? $fromEnv : (string) $this->command->secret('Password for '.self::EMAIL.' (hidden)');
        if (strlen($password) < 8 || strlen($password) > 72) {
            throw new RuntimeException('The password must be 8 to 72 characters.');
        }
        if ($fromEnv === '' && ! hash_equals($password, (string) $this->command->secret('Type the password again'))) {
            throw new RuntimeException('The passwords do not match. Nothing changed.');
        }

        DB::transaction(function () use ($password): void {
            (new User)->forceFill([
                'name' => self::NAME,
                'email' => self::EMAIL,
                'password' => Hash::make($password),
                'is_admin' => true,
                'preferred_locale' => 'my',
                'email_verified_at' => now(),
            ])->save();
        });
        $this->command->info('Administrator '.self::EMAIL.' created.'.($fromEnv !== '' ? ' Now remove ADMIN_ZIN_PASSWORD from .env.' : ''));
    }
}
