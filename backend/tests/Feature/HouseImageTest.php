<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HouseImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Accept' => 'application/json',
        ]);
    }

    public function test_super_admin_can_create_a_house_with_safe_logo_and_banner_images(): void
    {
        Storage::fake('public');

        $response = $this->actingAs($this->superAdmin())
            ->post('/api/admin/houses', [
                'code' => 'HOUSE-IMG-001',
                'name' => 'Image House',
                'logo' => UploadedFile::fake()->image('logo.png', 300, 200),
                'banner' => UploadedFile::fake()->image('banner.png', 1200, 400),
            ]);

        $response->assertCreated()
            ->assertJsonPath(
                'house.logo_url',
                fn (mixed $url): bool => is_string($url)
                    && str_contains($url, '/storage/house-images/')
                    && str_contains($url, '/logo-')
                    && str_ends_with($url, '.webp'),
            )
            ->assertJsonPath(
                'house.banner_url',
                fn (mixed $url): bool => is_string($url)
                    && str_contains($url, '/storage/house-images/')
                    && str_contains($url, '/banner-')
                    && str_ends_with($url, '.webp'),
            );

        $house = House::query()->where('code', 'HOUSE-IMG-001')->firstOrFail();
        $this->assertNotNull($house->logo_path);
        $this->assertNotNull($house->banner_path);
        Storage::disk('public')->assertExists([$house->logo_path, $house->banner_path]);

        foreach ([$house->logo_path, $house->banner_path] as $path) {
            $image = getimagesizefromstring((string) Storage::disk('public')->get($path));
            $this->assertIsArray($image);
            $this->assertSame('image/webp', $image['mime']);
        }
    }

    public function test_super_admin_can_replace_a_logo_and_remove_a_banner(): void
    {
        Storage::fake('public');

        $house = House::create([
            'code' => 'HOUSE-IMG-002',
            'name' => 'Existing Image House',
        ]);
        $oldLogoPath = "house-images/{$house->getKey()}/logo-old.webp";
        $oldBannerPath = "house-images/{$house->getKey()}/banner-old.webp";
        Storage::disk('public')->put($oldLogoPath, 'old logo');
        Storage::disk('public')->put($oldBannerPath, 'old banner');
        $house->logo_path = $oldLogoPath;
        $house->banner_path = $oldBannerPath;
        $house->save();

        $this->actingAs($this->superAdmin())
            ->post("/api/admin/houses/{$house->getKey()}", [
                '_method' => 'PATCH',
                'logo' => UploadedFile::fake()->image('replacement.png', 200, 200),
                'remove_banner' => '1',
            ])
            ->assertOk()
            ->assertJsonPath(
                'house.logo_url',
                fn (mixed $url): bool => is_string($url)
                    && str_contains($url, '/logo-')
                    && str_ends_with($url, '.webp'),
            )
            ->assertJsonPath('house.banner_url', null);

        $house->refresh();
        $this->assertNotSame($oldLogoPath, $house->logo_path);
        $this->assertNull($house->banner_path);
        Storage::disk('public')->assertMissing([$oldLogoPath, $oldBannerPath]);
        Storage::disk('public')->assertExists($house->logo_path);
    }

    public function test_unsupported_image_formats_are_rejected_without_creating_a_house(): void
    {
        $this->actingAs($this->superAdmin())
            ->post('/api/admin/houses', [
                'code' => 'HOUSE-IMG-003',
                'name' => 'Unsupported Image House',
                'logo' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['logo']);

        $this->assertDatabaseMissing('tenants', ['code' => 'HOUSE-IMG-003']);
    }

    public function test_images_over_five_megabytes_are_rejected(): void
    {
        $this->actingAs($this->superAdmin())
            ->post('/api/admin/houses', [
                'code' => 'HOUSE-IMG-004',
                'name' => 'Large Image House',
                'banner' => UploadedFile::fake()->image('banner.png', 300, 100)->size(5121),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['banner']);

        $this->assertDatabaseMissing('tenants', ['code' => 'HOUSE-IMG-004']);
    }

    private function superAdmin(): User
    {
        return User::factory()->create([
            'name' => 'Super Admin',
            'email' => 'super-admin@example.test',
            'legacy_role' => 'super_admin',
        ]);
    }
}
