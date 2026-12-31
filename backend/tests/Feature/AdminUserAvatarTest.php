<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminUserAvatarTest extends TestCase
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

    public function test_guests_cannot_upload_or_remove_a_user_avatar(): void
    {
        $member = $this->member();

        $this->post("/api/admin/users/{$member->id}/avatar", [
            'avatar' => UploadedFile::fake()->image('avatar.png', 200, 200),
        ])->assertUnauthorized();

        $this->deleteJson("/api/admin/users/{$member->id}/avatar")->assertUnauthorized();
    }

    public function test_regular_members_cannot_upload_or_remove_a_user_avatar(): void
    {
        $member = $this->member();
        $this->actingAs($this->member(['email' => 'other-member@example.test']));

        $this->post("/api/admin/users/{$member->id}/avatar", [
            'avatar' => UploadedFile::fake()->image('avatar.png', 200, 200),
        ])->assertForbidden();

        $this->deleteJson("/api/admin/users/{$member->id}/avatar")->assertForbidden();
    }

    public function test_super_admin_can_upload_and_replace_a_user_avatar(): void
    {
        $member = $this->member();
        $superAdmin = $this->superAdmin();
        $this->actingAs($superAdmin);

        $response = $this->post("/api/admin/users/{$member->id}/avatar", [
            'avatar' => UploadedFile::fake()->image('avatar.png', 1200, 800),
        ]);

        $response->assertOk();
        $avatarUrl = $response->json('user.avatar_url');
        $this->assertIsString($avatarUrl);
        $this->assertStringContainsString('/storage/user/avatar/', $avatarUrl);

        $member->refresh();
        $firstPath = $member->avatar_path;
        $this->assertIsString($firstPath);
        $this->assertStringStartsWith('user/avatar/', $firstPath);
        $this->assertStringEndsWith('.webp', $firstPath);
        Storage::disk('public')->assertExists($firstPath);

        $size = getimagesizefromstring((string) Storage::disk('public')->get($firstPath));
        $this->assertIsArray($size);
        $this->assertSame('image/webp', $size['mime']);
        $this->assertSame(512, $size[0]);
        $this->assertSame(512, $size[1]);

        $this->post("/api/admin/users/{$member->id}/avatar", [
            'avatar' => UploadedFile::fake()->image('replacement.jpg', 600, 600),
        ])->assertOk();

        $member->refresh();
        $secondPath = $member->avatar_path;

        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);

        $this->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonPath('users.0.avatar_url', $member->avatarUrl());
    }

    public function test_super_admin_can_remove_a_user_avatar(): void
    {
        $member = $this->member();
        $this->actingAs($this->superAdmin());

        $this->post("/api/admin/users/{$member->id}/avatar", [
            'avatar' => UploadedFile::fake()->image('avatar.png', 300, 300),
        ])->assertOk();
        $path = (string) $member->fresh()->avatar_path;

        $this->deleteJson("/api/admin/users/{$member->id}/avatar")
            ->assertOk()
            ->assertJsonPath('user.avatar_url', null);

        Storage::disk('public')->assertMissing($path);
        $this->assertNull($member->fresh()->avatar_path);
    }

    public function test_avatar_upload_rejects_invalid_files_and_tiny_images(): void
    {
        $member = $this->member();
        $this->actingAs($this->superAdmin());

        $this->post("/api/admin/users/{$member->id}/avatar", [
            'avatar' => UploadedFile::fake()->create('avatar.txt', 10, 'text/plain'),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['avatar']);

        $this->post("/api/admin/users/{$member->id}/avatar", [
            'avatar' => UploadedFile::fake()->image('tiny.png', 32, 32),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['avatar']);

        $this->post("/api/admin/users/{$member->id}/avatar", [
            'avatar' => UploadedFile::fake()->image('large.png', 1000, 1000)->size(6000),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['avatar']);

        $this->assertNull($member->fresh()->avatar_path);
    }

    public function test_super_admin_avatars_cannot_be_changed_or_removed(): void
    {
        $target = $this->superAdmin();
        $this->actingAs($this->superAdmin());

        $this->post("/api/admin/users/{$target->id}/avatar", [
            'avatar' => UploadedFile::fake()->image('avatar.png', 200, 200),
        ])->assertNotFound();

        $this->deleteJson("/api/admin/users/{$target->id}/avatar")->assertNotFound();

        $this->assertNull($target->fresh()->avatar_path);
    }

    public function test_deleting_a_user_removes_their_avatar_file(): void
    {
        $member = $this->member();
        $this->actingAs($this->superAdmin());

        $this->post("/api/admin/users/{$member->id}/avatar", [
            'avatar' => UploadedFile::fake()->image('avatar.png', 300, 300),
        ])->assertOk();
        $path = (string) $member->fresh()->avatar_path;

        $this->deleteJson("/api/admin/users/{$member->id}")->assertNoContent();

        Storage::disk('public')->assertMissing($path);
        $this->assertDatabaseMissing('users', ['id' => $member->id]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function member(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Avatar Member',
            'email' => 'avatar-member@example.test',
            'legacy_role' => 'member',
        ], $attributes));
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['legacy_role' => 'super_admin']);
    }
}
