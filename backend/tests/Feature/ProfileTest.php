<?php

namespace Tests\Feature;

use App\Mail\LoginOtpMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Origin', 'http://localhost:3000');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function admin(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Super Admin',
            'email' => 'admin@example.test',
            'password' => 'Correct-Horse-Battery-2',
            'legacy_role' => 'super_admin',
        ], $attributes));
    }

    public function test_guests_cannot_access_profile_endpoints(): void
    {
        $this->getJson('/api/profile')->assertUnauthorized();
        $this->patchJson('/api/profile', [
            'name' => 'Guest',
            'email' => 'guest@example.test',
        ])->assertUnauthorized();
        $this->putJson('/api/profile/password', [
            'current_password' => 'old-password',
            'password' => 'new-password-1',
            'password_confirmation' => 'new-password-1',
        ])->assertUnauthorized();
    }

    public function test_authenticated_user_can_view_profile(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('user.id', $admin->id)
            ->assertJsonPath('user.name', 'Super Admin')
            ->assertJsonPath('user.email', 'admin@example.test')
            ->assertJsonPath('user.role', 'super_admin')
            ->assertJsonStructure(['user' => ['id', 'name', 'email', 'role', 'roles', 'created_at']])
            ->assertJsonMissingPath('user.password');
    }

    public function test_user_can_update_name_and_email(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->patchJson('/api/profile', [
            'name' => 'New Admin Name',
            'email' => 'new-admin@example.test',
        ])
            ->assertOk()
            ->assertJsonPath('user.name', 'New Admin Name')
            ->assertJsonPath('user.email', 'new-admin@example.test');

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
            'name' => 'New Admin Name',
            'email' => 'new-admin@example.test',
        ]);
    }

    public function test_profile_update_can_keep_own_email(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->patchJson('/api/profile', [
            'name' => 'Admin Renamed',
            'email' => 'admin@example.test',
        ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Admin Renamed');
    }

    public function test_profile_update_validates_input_and_unique_email(): void
    {
        $admin = $this->admin();
        User::factory()->create(['email' => 'taken@example.test']);
        $this->actingAs($admin);

        $this->patchJson('/api/profile', ['name' => '', 'email' => 'not-an-email'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email']);

        $this->patchJson('/api/profile', ['name' => 'Admin', 'email' => 'taken@example.test'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_profile_update_ignores_role_and_password_fields(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->patchJson('/api/profile', [
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'role' => 'member',
            'password' => 'Hacked-Password-99',
        ])
            ->assertOk()
            ->assertJsonPath('user.role', 'super_admin');

        $admin->refresh();
        $this->assertSame('super_admin', $admin->legacy_role);
        $this->assertTrue(Hash::check('Correct-Horse-Battery-2', $admin->password));
    }

    public function test_password_change_requires_correct_current_password(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->putJson('/api/profile/password', [
            'current_password' => 'Wrong-Password-99',
            'password' => 'New-Password-123',
            'password_confirmation' => 'New-Password-123',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->assertTrue(Hash::check('Correct-Horse-Battery-2', $admin->fresh()->password));
    }

    public function test_password_change_validates_length_and_confirmation(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->putJson('/api/profile/password', [
            'current_password' => 'Correct-Horse-Battery-2',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->putJson('/api/profile/password', [
            'current_password' => 'Correct-Horse-Battery-2',
            'password' => 'New-Password-123',
            'password_confirmation' => 'Different-Password-123',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_user_can_change_password(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->putJson('/api/profile/password', [
            'current_password' => 'Correct-Horse-Battery-2',
            'password' => 'New-Password-123',
            'password_confirmation' => 'New-Password-123',
        ])
            ->assertOk()
            ->assertJson(['message' => 'Password updated.']);

        $admin->refresh();
        $this->assertTrue(Hash::check('New-Password-123', $admin->password));
        $this->assertFalse(Hash::check('Correct-Horse-Battery-2', $admin->password));
    }

    public function test_password_change_keeps_the_current_session_valid(): void
    {
        $admin = $this->admin();
        Mail::fake();
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        $loginResponse = $this->postJson('/api/auth/login', [
            'email' => 'admin@example.test',
            'password' => 'Correct-Horse-Battery-2',
        ])->assertAccepted();
        $mail = Mail::queued(LoginOtpMail::class)->first();
        $this->assertNotNull($mail);

        $this->postJson('/api/auth/login/verify', [
            'challenge_id' => $loginResponse->json('challenge_id'),
            'code' => $mail->code,
        ])->assertOk();

        $this->putJson('/api/profile/password', [
            'current_password' => 'Correct-Horse-Battery-2',
            'password' => 'New-Password-123',
            'password_confirmation' => 'New-Password-123',
        ])->assertOk();

        $this->getJson('/api/profile')->assertOk();
        $this->assertAuthenticatedAs($admin->fresh());
    }
}
