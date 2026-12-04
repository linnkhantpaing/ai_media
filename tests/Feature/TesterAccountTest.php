<?php

namespace Tests\Feature;

use App\Models\CustomerPackageAssignment;
use App\Models\MediaProject;
use App\Models\MediaRun;
use App\Models\User;
use App\Services\Media\MediaRenderer;
use App\Services\StudioPreferences;
use App\Services\UsageLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class TesterAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['operations.auto_launch_allowed' => false]);
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($this->admin, 'admin');
        Notification::fake();
    }

    private function create(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/admin/users/testers', array_replace(['request_id' => (string) Str::uuid(), 'name' => 'QA Tester',
            'email' => 'Tester@Example.test', 'password' => Str::password(16), 'preferred_locale' => 'my'], $extra));
    }

    public function test_admin_creates_a_tester_with_no_package_and_no_email(): void
    {
        $password = Str::password(16);
        $this->create(['password' => $password])->assertCreated()->assertJsonPath('customer.tester', true)->assertJsonPath('customer.package', null);

        $tester = User::where('email', 'tester@example.test')->firstOrFail();
        $this->assertTrue($tester->is_tester);
        $this->assertFalse($tester->is_admin);
        $this->assertFalse($tester->managed_account);
        $this->assertTrue(Hash::check($password, $tester->password));
        $this->assertFalse(CustomerPackageAssignment::where('user_id', $tester->id)->exists());
        Notification::assertNothingSent();
        $this->getJson('/admin/users')->assertJsonPath('users.0.tester', true);
    }

    public function test_tester_requests_are_validated_and_replays_create_one_account(): void
    {
        $id = (string) Str::uuid();
        $password = Str::password(16);
        $this->create(['request_id' => $id, 'password' => $password])->assertCreated();
        $this->create(['request_id' => $id, 'password' => $password])->assertOk();
        $this->assertSame(1, User::where('is_tester', true)->count());
        $this->create()->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->create(['email' => 'short@example.test', 'password' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_tester_cannot_be_given_a_package_through_edit(): void
    {
        $this->create()->assertCreated();
        $tester = User::where('is_tester', true)->firstOrFail();
        $this->patchJson('/admin/users/'.$tester->id, ['request_id' => (string) Str::uuid(), 'revision' => $tester->account_revision, 'name' => 'Changed', 'email' => $tester->email, 'preferred_locale' => 'en', 'note' => ''])
            ->assertStatus(422);
        $this->assertSame('QA Tester', $tester->fresh()->name);
    }

    public function test_tester_has_every_feature_and_no_plan_limits(): void
    {
        $tester = User::factory()->create(['is_tester' => true, 'managed_account' => false]);
        $project = MediaProject::factory()->create(['user_id' => $tester->id]);
        $run = MediaRun::factory()->create(['media_project_id' => $project->id]);

        $this->assertTrue(app(UsageLedger::class)->hasProcessingAccess($tester));
        $this->assertSame([], app(UsageLedger::class)->featureErrors($project, ['mode' => 'dub', 'keep_background' => true, 'output' => 'burn']));
        $this->assertNull(app(UsageLedger::class)->quote($project));
        $this->assertNull(app(StudioPreferences::class)->features($tester));
        foreach (['brand_logo', 'post_kit', 'music'] as $feature) {
            $this->assertTrue(MediaRenderer::planAllows($run, $feature), $feature);
        }
    }

    public function test_customers_cannot_create_testers(): void
    {
        $customer = User::factory()->create();
        $this->actingAs($customer, 'web');
        auth('admin')->logout();
        $response = $this->postJson('/admin/users/testers', ['request_id' => (string) Str::uuid(), 'name' => 'X', 'email' => 'x@example.test', 'password' => Str::password(16)]);
        $this->assertContains($response->status(), [401, 403, 404]);
        $this->assertFalse(User::where('email', 'x@example.test')->exists());
    }
}
