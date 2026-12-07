<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminZinSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminZinSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeder_creates_the_admin_without_any_typing_and_runs_safely_twice(): void
    {
        $this->artisan('db:seed', ['--class' => 'AdminZinSeeder', '--force' => true])->assertSuccessful();

        $admin = User::where('email', AdminZinSeeder::EMAIL)->firstOrFail();
        $this->assertTrue((bool) $admin->is_admin);
        $this->assertSame(AdminZinSeeder::PASSWORD_HASH, $admin->password, 'Stored as given, not hashed twice.');

        $this->artisan('db:seed', ['--class' => 'AdminZinSeeder', '--force' => true])->assertSuccessful();
        $this->assertSame(1, User::where('email', AdminZinSeeder::EMAIL)->count());
    }
}
