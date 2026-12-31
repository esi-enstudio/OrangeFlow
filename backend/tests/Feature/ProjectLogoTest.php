<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProjectLogoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Accept' => 'application/json',
        ]);
    }

    private function user(string $role, string $email): User
    {
        return User::factory()->create([
            'name' => ucfirst($role),
            'email' => $email,
            'password' => 'Correct-Horse-Battery-2',
            'legacy_role' => $role,
        ]);
    }

    public function test_public_branding_endpoint_returns_null_until_logo_is_uploaded(): void
    {
        $this->getJson('/api/branding')
            ->assertOk()
            ->assertExactJson(['logo_url' => null]);
    }

    public function test_guest_cannot_upload_project_logo(): void
    {
        $this->post('/api/admin/project-logo', [
            'logo' => UploadedFile::fake()->image('logo.png', 300, 200),
        ])->assertUnauthorized();
    }

    public function test_regular_user_cannot_upload_project_logo(): void
    {
        $this->actingAs($this->user('member', 'member@example.test'));

        $this->post('/api/admin/project-logo', [
            'logo' => UploadedFile::fake()->image('logo.png', 300, 200),
        ])->assertForbidden();
    }

    public function test_super_admin_can_upload_a_150_by_150_webp_logo(): void
    {
        $this->actingAs($this->user('super_admin', 'admin@example.test'));

        $this->post('/api/admin/project-logo', [
            'logo' => UploadedFile::fake()->image('logo.png', 300, 200),
        ])->assertOk()->assertJsonPath('logo_url', fn (string $url): bool => str_contains($url, '/storage/project/logo.webp'));

        Storage::disk('public')->assertExists('project/logo.webp');
        $size = getimagesizefromstring((string) Storage::disk('public')->get('project/logo.webp'));

        $this->assertIsArray($size);
        $this->assertSame('image/webp', $size['mime']);
        $this->assertSame(150, $size[0]);
        $this->assertSame(150, $size[1]);

        $this->getJson('/api/branding')
            ->assertOk()
            ->assertJsonPath('logo_url', fn (string $url): bool => str_contains($url, '/storage/project/logo.webp'));
    }

    public function test_project_logo_upload_accepts_500_kb_and_rejects_501_kb(): void
    {
        $this->actingAs($this->user('super_admin', 'admin@example.test'));

        $this->post('/api/admin/project-logo', [
            'logo' => UploadedFile::fake()->image('logo.png', 300, 200)->size(500),
        ])->assertOk();

        $this->post('/api/admin/project-logo', [
            'logo' => UploadedFile::fake()->image('large.png', 300, 200)->size(501),
        ])->assertUnprocessable()->assertJsonValidationErrors(['logo']);
    }

    public function test_unsupported_logo_is_rejected(): void
    {
        $this->actingAs($this->user('super_admin', 'admin@example.test'));

        $this->post('/api/admin/project-logo', [
            'logo' => UploadedFile::fake()->create('logo.gif', 10, 'image/gif'),
        ])->assertUnprocessable()->assertJsonValidationErrors(['logo']);
    }

    public function test_storage_failure_is_reported_as_a_storage_error(): void
    {
        $this->actingAs($this->user('super_admin', 'admin@example.test'));

        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')
            ->once()
            ->with('project/logo.webp', \Mockery::type('string'))
            ->andReturn(false);
        Storage::shouldReceive('disk')->once()->with('public')->andReturn($disk);

        $this->post('/api/admin/project-logo', [
            'logo' => UploadedFile::fake()->image('logo.png', 300, 200),
        ])
            ->assertInternalServerError()
            ->assertJson([
                'message' => 'The project logo could not be stored. Please try again later.',
            ]);
    }

    public function test_invalid_image_does_not_replace_existing_logo(): void
    {
        $this->actingAs($this->user('super_admin', 'admin@example.test'));

        $this->post('/api/admin/project-logo', [
            'logo' => UploadedFile::fake()->image('original.png', 300, 200),
        ])->assertOk();
        $existing = Storage::disk('public')->get('project/logo.webp');

        $this->post('/api/admin/project-logo', [
            'logo' => UploadedFile::fake()->createWithContent('broken.png', $this->corruptPng()),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['logo'])
            ->assertJsonPath(
                'errors.logo.0',
                'The uploaded image could not be processed. Please try another image.',
            );

        $this->assertSame($existing, Storage::disk('public')->get('project/logo.webp'));
    }

    private function corruptPng(): string
    {
        $chunk = static function (string $type, string $data): string {
            return pack('N', strlen($data))
                .$type
                .$data
                .pack('N', crc32($type.$data));
        };

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0))
            .$chunk('IDAT', 'not image data')
            .$chunk('IEND', '');
    }
}
