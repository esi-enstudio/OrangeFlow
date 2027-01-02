<?php

namespace App\Services;

use App\Exceptions\PaymentLogoProcessingException;
use App\Exceptions\PaymentLogoStorageException;
use App\Models\PaymentMethod;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class PaymentMethodLogoService
{
    private const MAX_DIMENSION = 512;

    public function __construct(private readonly SquareImageProcessor $images) {}

    public function store(UploadedFile $file): string
    {
        try {
            $contents = $this->images->toWebp($file, self::MAX_DIMENSION);
        } catch (RuntimeException $exception) {
            throw new PaymentLogoProcessingException(
                'The uploaded payment method logo could not be processed.',
                previous: $exception,
            );
        }

        $path = 'payment-methods/'.Str::uuid()->toString().'.webp';

        try {
            $stored = $this->disk()->put($path, $contents);
        } catch (RuntimeException $exception) {
            throw new PaymentLogoStorageException(
                'Unable to store the payment method logo.',
                previous: $exception,
            );
        }

        if ($stored === false) {
            throw new PaymentLogoStorageException('Unable to store the payment method logo.');
        }

        return $path;
    }

    public function delete(?string $path): void
    {
        if ($path === null) {
            return;
        }

        try {
            $this->disk()->delete($path);
        } catch (\Throwable) {
            // Cleanup failures must not mask the original request outcome.
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk(PaymentMethod::logoDisk());
    }
}
