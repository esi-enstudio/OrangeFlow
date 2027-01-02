<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AvatarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config(['filesystems.avatar_disk' => 'public']);
        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Accept' => 'application/json',
        ]);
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

    public function test_guests_cannot_upload_or_remove_avatar(): void
    {
        $this->post('/api/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.png', 200, 200),
        ])->assertUnauthorized();

        $this->delete('/api/profile/avatar')->assertUnauthorized();
    }

    public function test_user_can_upload_a_compressed_square_webp_avatar(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $response = $this->post('/api/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.png', 1200, 800),
        ]);

        $response->assertOk();
        $avatarUrl = $response->json('user.avatar_url');
        $this->assertIsString($avatarUrl);
        $this->assertStringContainsString('/storage/user/avatar/', $avatarUrl);

        $admin->refresh();
        $path = $admin->avatar_path;
        $this->assertIsString($path);
        $this->assertStringStartsWith('user/avatar/', $path);
        $this->assertStringEndsWith('.webp', $path);
        Storage::disk('public')->assertExists($path);

        $contents = (string) Storage::disk('public')->get($path);
        $size = getimagesizefromstring($contents);
        $this->assertIsArray($size);
        $this->assertSame('image/webp', $size['mime']);
        $this->assertSame(512, $size[0]);
        $this->assertSame(512, $size[1]);
        $this->assertLessThan(512 * 1024, strlen($contents));
    }

    public function test_avatar_upload_rejects_invalid_files_and_tiny_images(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->post('/api/profile/avatar', [
            'avatar' => UploadedFile::fake()->create('avatar.txt', 10, 'text/plain'),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['avatar']);

        $this->post('/api/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('tiny.png', 32, 32),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['avatar']);

        $this->post('/api/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('large.png', 1000, 1000)->size(6000),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['avatar']);

        $this->assertNull($admin->fresh()->avatar_path);
    }

    public function test_uploading_a_new_avatar_replaces_the_old_file(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->post('/api/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('first.png', 400, 400),
        ])->assertOk();
        $firstPath = (string) $admin->fresh()->avatar_path;

        $this->post('/api/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('second.jpg', 900, 600),
        ])->assertOk();
        $secondPath = (string) $admin->fresh()->avatar_path;

        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);
    }

    public function test_user_can_remove_avatar(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->post('/api/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.png', 300, 300),
        ])->assertOk();
        $path = (string) $admin->fresh()->avatar_path;

        $this->delete('/api/profile/avatar')
            ->assertOk()
            ->assertJsonPath('user.avatar_url', null);

        Storage::disk('public')->assertMissing($path);
        $this->assertNull($admin->fresh()->avatar_path);
    }

    public function test_profile_and_auth_payloads_include_avatar_url(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->post('/api/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('avatar.png', 300, 300),
        ])->assertOk();

        $profileUrl = $this->getJson('/api/profile')->assertOk()->json('user.avatar_url');
        $this->assertIsString($profileUrl);

        $this->getJson('/api/auth/user')
            ->assertOk()
            ->assertJsonPath('user.avatar_url', $profileUrl);
    }

    public function test_profile_update_cannot_change_avatar_path(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->patchJson('/api/profile', [
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'phone' => '01712345678',
            'avatar_path' => 'user/avatar/evil.webp',
        ])->assertOk();

        $this->assertNull($admin->fresh()->avatar_path);
    }
}
