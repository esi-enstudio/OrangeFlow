<?php

namespace Tests\Feature;

use App\Mail\LoginOtpMail;
use App\Models\House;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuperAdminAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    public function test_sanctum_csrf_cookie_endpoint_sets_csrf_cookie(): void
    {
        $response = $this->get('/sanctum/csrf-cookie');

        $response->assertNoContent();
        $this->assertContains(
            'XSRF-TOKEN',
            array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies()),
        );
    }

    public function test_api_middleware_group_is_stateful_for_sanctum(): void
    {
        $apiMiddleware = app('router')->getMiddlewareGroups()['api'];

        $this->assertContains(
            EnsureFrontendRequestsAreStateful::class,
            $apiMiddleware,
        );
        $this->assertContains('localhost:3000', config('sanctum.stateful'));
    }

    public function test_authenticated_routes_use_the_sanctum_guard(): void
    {
        $routes = app('router')->getRoutes();
        $userRoute = collect($routes)->first(
            fn (RoutingRoute $route): bool => $route->uri() === 'api/auth/user',
        );
        $logoutRoute = collect($routes)->first(
            fn (RoutingRoute $route): bool => $route->uri() === 'api/auth/logout',
        );

        $this->assertNotNull($userRoute);
        $this->assertNotNull($logoutRoute);
        $this->assertContains('auth:sanctum', $userRoute->gatherMiddleware());
        $this->assertContains('auth:sanctum', $logoutRoute->gatherMiddleware());
    }

    public function test_current_user_endpoint_rejects_guests(): void
    {
        $this->getJson('/api/auth/user')->assertUnauthorized();
    }

    public function test_new_users_default_to_the_member_role(): void
    {
        $user = User::factory()->create();

        $this->assertSame('member', $user->fresh()->legacy_role);
    }

    public function test_super_admin_marker_is_preserved_in_the_compatibility_payload(): void
    {
        $admin = User::factory()->create(['legacy_role' => 'super_admin']);

        $this->assertTrue($admin->isSuperAdmin());
        $this->assertSame('super_admin', $admin->toAuthPayload()['role']);
        $this->assertIsArray($admin->toAuthPayload()['roles']);
    }

    public function test_super_admin_gate_grants_abilities_without_granting_them_to_members(): void
    {
        Gate::define('manage-houses', fn (User $user): bool => false);

        $admin = User::factory()->create(['legacy_role' => 'super_admin']);
        $member = User::factory()->create(['legacy_role' => 'member']);

        $this->assertTrue(Gate::forUser($admin)->allows('manage-houses'));
        $this->assertFalse(Gate::forUser($member)->allows('manage-houses'));
    }

    public function test_current_house_roles_are_returned_for_a_valid_session_membership(): void
    {
        $house = House::create(['code' => 'HOUSE-001', 'name' => 'Assigned House']);
        $member = User::factory()->create(['legacy_role' => 'member']);

        setPermissionsTeamId($house->id);
        try {
            $role = Role::create([
                'name' => 'operator',
                'guard_name' => 'web',
                'house_id' => $house->id,
            ]);
            $member->assignRole($role);
        } finally {
            setPermissionsTeamId(null);
        }

        $this->actingAs($member)
            ->withSession(['active_house_id' => $house->id])
            ->getJson('/api/auth/user')
            ->assertOk()
            ->assertJsonPath('user.roles', ['operator']);
    }

    public function test_legacy_role_cannot_be_changed_through_mass_assignment(): void
    {
        $user = User::create([
            'name' => 'Untrusted User',
            'email' => 'untrusted@example.test',
            'password' => 'password',
            'legacy_role' => 'super_admin',
        ]);

        $this->assertSame('member', $user->fresh()->legacy_role);
    }

    public function test_invalid_password_is_rejected_and_members_can_request_otp(): void
    {
        $member = User::factory()->create([
            'email' => 'member@example.test',
            'password' => 'Correct-Horse-Battery-2',
        ]);
        Mail::fake();
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        $invalidPassword = $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'wrong-password',
        ]);
        $memberLogin = $this->postJson('/api/auth/login', [
            'email' => $member->email,
            'password' => 'Correct-Horse-Battery-2',
        ]);

        $invalidPassword->assertUnprocessable();
        $memberLogin
            ->assertAccepted()
            ->assertJsonPath('otp_required', true);
        $this->assertGuest('web');
    }

    public function test_user_can_sign_in_with_phone_number(): void
    {
        $member = User::factory()->create([
            'email' => 'phone-login@example.test',
            'phone' => '01712345678',
            'password' => 'Correct-Horse-Battery-2',
            'login_otp_enabled' => false,
        ]);
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        $this->postJson('/api/auth/login', [
            'email' => '01712345678',
            'password' => 'Correct-Horse-Battery-2',
        ])
            ->assertOk()
            ->assertJsonPath('user.email', 'phone-login@example.test');

        $this->assertAuthenticatedAs($member);
    }

    public function test_phone_login_with_otp_returns_the_email_destination(): void
    {
        User::factory()->create([
            'email' => 'phone-otp@example.test',
            'phone' => '01812345678',
            'password' => 'Correct-Horse-Battery-2',
        ]);
        Mail::fake();
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        $this->postJson('/api/auth/login', [
            'email' => '01812345678',
            'password' => 'Correct-Horse-Battery-2',
        ])
            ->assertAccepted()
            ->assertJsonPath('otp_required', true)
            ->assertJsonPath('email', 'phone-otp@example.test');

        $this->assertNotNull(Mail::queued(LoginOtpMail::class)->first());
    }

    public function test_login_rejects_an_identifier_that_is_neither_email_nor_phone(): void
    {
        $this->postJson('/api/auth/login', [
            'email' => 'not-an-email-or-phone',
            'password' => 'Correct-Horse-Battery-2',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_login_is_limited_to_three_attempts_per_minute(): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/api/auth/login', [
                'email' => 'missing@example.test',
                'password' => 'wrong-password',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/auth/login', [
            'email' => 'missing@example.test',
            'password' => 'wrong-password',
        ])->assertTooManyRequests();
    }

    public function test_super_admin_can_sign_in_and_session_is_regenerated(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin@example.test',
            'password' => 'Correct-Horse-Battery-2',
            'legacy_role' => 'super_admin',
        ]);
        Mail::fake();
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $oldSessionId = app('session')->driver()->getId();

        $loginResponse = $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'Correct-Horse-Battery-2',
        ]);
        $loginResponse
            ->assertAccepted()
            ->assertJsonPath('otp_required', true);

        $this->assertGuest('web');
        $mail = Mail::queued(LoginOtpMail::class)->first();
        $this->assertNotNull($mail);

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $loginResponse->json('challenge_id'),
            'code' => $mail->code,
        ])
            ->assertOk()
            ->assertJsonPath('user.id', $admin->id)
            ->assertJsonPath('user.role', 'super_admin');

        $this->assertNotSame($oldSessionId, app('session')->driver()->getId());
        $this->assertAuthenticatedAs($admin);
    }

    public function test_logout_invalidates_the_authenticated_session(): void
    {
        $admin = User::factory()->create(['legacy_role' => 'super_admin']);
        $this->actingAs($admin);

        $this->postJson('/api/auth/logout')
            ->assertOk()
            ->assertJson(['message' => 'Signed out.']);

        $this->assertGuest('web');
    }

    public function test_admin_bootstrap_generates_a_password_and_refuses_a_second_admin(): void
    {
        Artisan::call('admin:create', ['email' => 'admin@example.test']);
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/Temporary password: (\S+)/', $output);
        preg_match('/Temporary password: (\S+)/', $output, $matches);
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $this->assertSame('super_admin', $admin->legacy_role);
        $this->assertTrue(Hash::check($matches[1], $admin->password));

        $this->assertSame(1, Artisan::call('admin:create', ['email' => 'another@example.test']));
        $this->assertDatabaseMissing('users', ['email' => 'another@example.test']);
    }
}
