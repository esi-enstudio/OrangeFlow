<?php

namespace App\Services;

use App\Models\User;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class AvatarService
{
    private const MAX_DIMENSION = 512;

    private const WEBP_QUALITY = 80;

    public function store(User $user, UploadedFile $file): void
    {
        $source = $this->readImage($file);
        $source = $this->fixOrientation($source, $file);
        $square = $this->squareThumbnail($source, self::MAX_DIMENSION);

        $contents = $this->encodeWebp($square);
        imagedestroy($square);

        $relativePath = 'user/avatar/'.$user->id.'-'.Str::uuid()->toString().'.webp';
        $disk = $this->disk();

        if ($disk->put($relativePath, $contents) === false) {
            throw new RuntimeException('Unable to store the avatar image.');
        }

        $previousPath = $user->avatar_path;
        $user->avatar_path = $relativePath;
        $user->save();

        if ($previousPath !== null && $previousPath !== $relativePath) {
            $disk->delete($previousPath);
        }
    }

    public function delete(User $user): void
    {
        if ($user->avatar_path === null) {
            return;
        }

        $this->disk()->delete($user->avatar_path);

        $user->avatar_path = null;
        $user->save();
    }

    private function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk((string) config('filesystems.avatar_disk', 'public'));
    }

    private function readImage(UploadedFile $file): GdImage
    {
        $path = (string) $file->getRealPath();
        $mime = (string) $file->getMimeType();

        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
            default => false,
        };

        if (! $image instanceof GdImage) {
            throw new RuntimeException('The uploaded file is not a supported image.');
        }

        if ($mime === 'image/png') {
            imagepalettetotruecolor($image);
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        return $image;
    }

    private function fixOrientation(GdImage $image, UploadedFile $file): GdImage
    {
        if ($file->getMimeType() !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data((string) $file->getRealPath());
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        if ($rotated instanceof GdImage) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }

    private function squareThumbnail(GdImage $image, int $maxDimension): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $size = min($width, $height);
        $offsetX = (int) floor(($width - $size) / 2);
        $offsetY = (int) floor(($height - $size) / 2);
        $target = min($size, $maxDimension);

        $canvas = imagecreatetruecolor($target, $target);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);

        imagecopyresampled(
            $canvas,
            $image,
            0,
            0,
            $offsetX,
            $offsetY,
            $target,
            $target,
            $size,
            $size,
        );

        imagedestroy($image);

        return $canvas;
    }

    private function encodeWebp(GdImage $image): string
    {
        ob_start();
        $encoded = imagewebp($image, null, self::WEBP_QUALITY);
        $contents = ob_get_clean();

        if (! $encoded || ! is_string($contents) || $contents === '') {
            throw new RuntimeException('Unable to encode the avatar image.');
        }

        return $contents;
    }
}
