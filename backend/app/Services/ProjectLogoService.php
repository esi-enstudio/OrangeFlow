<?php

namespace App\Services;

use App\Exceptions\ProjectLogoProcessingException;
use App\Exceptions\ProjectLogoStorageException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ProjectLogoService
{
    private const LOGO_PATH = 'project/logo.webp';

    private const LOGO_VERSION_CACHE_KEY = 'project-logo-version';

    public function __construct(private readonly SquareImageProcessor $images) {}

    public function logoUrl(): ?string
    {
        $disk = $this->disk();

        if (! $disk->exists(self::LOGO_PATH)) {
            return null;
        }

        $url = $disk->url(self::LOGO_PATH);
        $version = Cache::remember(
            self::LOGO_VERSION_CACHE_KEY,
            now()->addHour(),
            fn (): string => md5((string) $disk->get(self::LOGO_PATH)),
        );
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.'v='.$version;
    }

    public function store(UploadedFile $file): string
    {
        try {
            $contents = $this->images->toWebp($file, 150, exactDimensions: true);
        } catch (RuntimeException $exception) {
            throw new ProjectLogoProcessingException(
                'The uploaded project logo could not be processed.',
                previous: $exception,
            );
        }

        try {
            $stored = $this->disk()->put(self::LOGO_PATH, $contents);
        } catch (RuntimeException $exception) {
            throw new ProjectLogoStorageException(
                'Unable to store the project logo.',
                previous: $exception,
            );
        }

        if ($stored === false) {
            throw new ProjectLogoStorageException('Unable to store the project logo.');
        }

        Cache::put(self::LOGO_VERSION_CACHE_KEY, md5($contents), now()->addHour());

        try {
            $logoUrl = $this->logoUrl();
        } catch (RuntimeException $exception) {
            throw new ProjectLogoStorageException(
                'Unable to verify the stored project logo.',
                previous: $exception,
            );
        }

        return $logoUrl ?? throw new ProjectLogoStorageException('The project logo was not stored.');
    }

    private function disk(): Filesystem
    {
        return Storage::disk('public');
    }
}
