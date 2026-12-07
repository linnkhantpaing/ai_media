<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Creates the second administrator account with no typing. The code holds only the bcrypt hash of
 * the password, never the password itself.
 *
 *   php artisan db:seed --class=AdminZinSeeder            (local)
 *   php artisan db:seed --class=AdminZinSeeder --force    (server)
 */
class AdminZinSeeder extends Seeder
{
    public const NAME = 'Admin Zin';

    public const EMAIL = 'adminzin@gmail.com';

    public const PASSWORD_HASH = '$2y$12$yKpzO3fAPo66Zh2I0h0RhO.CvgV5EeOkZfBlbqennkVjAaCiaXtJS';

    public function run(): void
    {
        $existing = User::where('email', self::EMAIL)->first();
        if ($existing) {
            $this->command?->warn($existing->is_admin
                ? self::EMAIL.' is already an administrator. Nothing changed.'
                : self::EMAIL.' belongs to a customer account. Nothing changed.');

            return;
        }

        DB::transaction(function (): void {
            $user = (new User)->forceFill([
                'name' => self::NAME,
                'email' => self::EMAIL,
                'password' => bin2hex(random_bytes(16)),
                'is_admin' => true,
                'preferred_locale' => 'my',
                'email_verified_at' => now(),
            ]);
            $user->save();
            // The ready-made hash is stored as it is (the model would otherwise hash it again).
            DB::table('users')->where('id', $user->id)->update(['password' => self::PASSWORD_HASH]);
        });
        $this->command?->info('Administrator '.self::EMAIL.' created.');
    }
}
