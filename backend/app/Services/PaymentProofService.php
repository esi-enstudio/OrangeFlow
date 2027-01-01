<?php

namespace App\Services;

use App\Exceptions\PaymentProofProcessingException;
use App\Exceptions\PaymentProofStorageException;
use App\Models\PaymentSubmission;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentProofService
{
    private const MAX_DIMENSION = 2400;

    public function __construct(private readonly SquareImageProcessor $images) {}

    public function process(UploadedFile $file): string
    {
        try {
            return $this->images->toWebpPreservingAspect($file, self::MAX_DIMENSION);
        } catch (RuntimeException $exception) {
            throw new PaymentProofProcessingException(
                'The uploaded payment proof could not be processed.',
                previous: $exception,
            );
        }
    }

    public function generatePath(string $houseId): string
    {
        return 'payment-proofs/'.$houseId.'/'.Str::uuid()->toString().'.webp';
    }

    public function store(string $path, string $contents): void
    {
        try {
            $stored = $this->disk()->put($path, $contents);
        } catch (RuntimeException $exception) {
            throw new PaymentProofStorageException(
                'Unable to store the payment proof.',
                previous: $exception,
            );
        }

        if ($stored === false) {
            throw new PaymentProofStorageException('Unable to store the payment proof.');
        }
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

    public function response(PaymentSubmission $payment): StreamedResponse
    {
        $path = $payment->proof_path;

        if ($path === null || ! $this->disk()->exists($path)) {
            abort(404, 'Payment proof not found.');
        }

        return $this->disk()->response(
            $path,
            'payment-proof-'.$payment->getKey().'.webp',
            [
                'Content-Type' => 'image/webp',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ],
            'inline',
        );
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('billing.payment_proof_disk', 'local'));
    }
}
