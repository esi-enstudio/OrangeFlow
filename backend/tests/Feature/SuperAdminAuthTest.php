<?php

namespace Tests\Feature;

use App\Mail\LoginOtpMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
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

        $this->assertSame('member', $user->fresh()->role);
    }

    public function test_role_cannot_be_changed_through_mass_assignment(): void
    {
        $user = User::create([
            'name' => 'Untrusted User',
            'email' => 'untrusted@example.test',
            'password' => 'password',
            'role' => 'super_admin',
        ]);

        $this->assertSame('member', $user->fresh()->role);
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
            'role' => 'super_admin',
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
        $admin = User::factory()->create(['role' => 'super_admin']);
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
        $this->assertSame('super_admin', $admin->role);
        $this->assertTrue(Hash::check($matches[1], $admin->password));

        $this->assertSame(1, Artisan::call('admin:create', ['email' => 'another@example.test']));
        $this->assertDatabaseMissing('users', ['email' => 'another@example.test']);
    }
}
