<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminZinSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        putenv('ADMIN_ZIN_PASSWORD');
        unset($_ENV['ADMIN_ZIN_PASSWORD'], $_SERVER['ADMIN_ZIN_PASSWORD']);
        parent::tearDown();
    }

    public function test_the_password_from_env_creates_the_admin_without_typing(): void
    {
        putenv('ADMIN_ZIN_PASSWORD=synthetic-pass-123');
        $_ENV['ADMIN_ZIN_PASSWORD'] = $_SERVER['ADMIN_ZIN_PASSWORD'] = 'synthetic-pass-123';

        $this->artisan('db:seed', ['--class' => 'AdminZinSeeder', '--force' => true])->assertSuccessful();

        $admin = User::where('email', 'adminzin@gmail.com')->firstOrFail();
        $this->assertTrue((bool) $admin->is_admin);
        $this->assertTrue(Hash::check('synthetic-pass-123', $admin->password));
    }

    public function test_without_env_the_password_is_asked_for_twice(): void
    {
        $this->artisan('db:seed', ['--class' => 'AdminZinSeeder', '--force' => true])
            ->expectsQuestion('Password for adminzin@gmail.com (hidden)', 'typed-pass-456')
            ->expectsQuestion('Type the password again', 'typed-pass-456')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('typed-pass-456', User::where('email', 'adminzin@gmail.com')->value('password')));
    }
}
