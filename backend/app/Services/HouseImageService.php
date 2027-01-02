<?php

namespace App\Services;

use App\Exceptions\HouseImageProcessingException;
use App\Exceptions\HouseImageStorageException;
use App\Models\House;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class HouseImageService
{
    private const LOGO_MAX_DIMENSION = 512;

    private const BANNER_MAX_DIMENSION = 1920;

    public function __construct(private readonly SquareImageProcessor $images) {}

    public function processLogo(UploadedFile $file): string
    {
        return $this->process($file, self::LOGO_MAX_DIMENSION);
    }

    public function processBanner(UploadedFile $file): string
    {
        return $this->process($file, self::BANNER_MAX_DIMENSION);
    }

    public function storeLogo(House $house, string $contents): string
    {
        return $this->store($house, 'logo', $contents);
    }

    public function storeBanner(House $house, string $contents): string
    {
        return $this->store($house, 'banner', $contents);
    }

    public function url(?string $path): ?string
    {
        return $path === null ? null : $this->disk()->url($path);
    }

    public function delete(?string $path): void
    {
        if ($path !== null && ! $this->disk()->delete($path)) {
            Log::warning('House image file could not be deleted.', ['path' => $path]);
        }
    }

    private function process(UploadedFile $file, int $maxDimension): string
    {
        try {
            return $this->images->toWebpPreservingAspect($file, $maxDimension);
        } catch (RuntimeException $exception) {
            throw new HouseImageProcessingException(
                'The uploaded House image could not be processed.',
                previous: $exception,
            );
        }
    }

    private function store(House $house, string $type, string $contents): string
    {
        $path = "house-images/{$house->getKey()}/{$type}-".Str::uuid()->toString().'.webp';

        try {
            $stored = $this->disk()->put($path, $contents);
        } catch (RuntimeException $exception) {
            throw new HouseImageStorageException(
                'Unable to store the House image.',
                previous: $exception,
            );
        }

        if ($stored === false) {
            throw new HouseImageStorageException('Unable to store the House image.');
        }

        return $path;
    }

    private function disk(): Filesystem
    {
        return Storage::disk('public');
    }
}
