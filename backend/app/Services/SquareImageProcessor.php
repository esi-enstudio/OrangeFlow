<?php

namespace App\Services;

use GdImage;
use Illuminate\Http\UploadedFile;
use RuntimeException;

class SquareImageProcessor
{
    private const WEBP_QUALITY = 80;

    public function toWebp(
        UploadedFile $file,
        int $maxDimension,
        bool $exactDimensions = false,
    ): string {
        $source = $this->fixOrientation($this->readImage($file), $file);
        $square = $this->squareThumbnail($source, $maxDimension, $exactDimensions);

        try {
            return $this->encodeWebp($square);
        } finally {
            imagedestroy($square);
        }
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

    private function squareThumbnail(
        GdImage $image,
        int $maxDimension,
        bool $exactDimensions,
    ): GdImage {
        $width = imagesx($image);
        $height = imagesy($image);
        $size = min($width, $height);
        $offsetX = (int) floor(($width - $size) / 2);
        $offsetY = (int) floor(($height - $size) / 2);
        $target = $exactDimensions ? $maxDimension : min($size, $maxDimension);

        if ($size < 1 || $target < 1) {
            imagedestroy($image);
            throw new RuntimeException('The uploaded image has invalid dimensions.');
        }

        $canvas = imagecreatetruecolor($target, $target);

        if (! $canvas instanceof GdImage) {
            imagedestroy($image);
            throw new RuntimeException('Unable to process the uploaded image.');
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);

        $copied = imagecopyresampled(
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

        if (! $copied) {
            imagedestroy($canvas);
            throw new RuntimeException('Unable to process the uploaded image.');
        }

        return $canvas;
    }

    private function encodeWebp(GdImage $image): string
    {
        ob_start();
        $encoded = imagewebp($image, null, self::WEBP_QUALITY);
        $contents = ob_get_clean();

        if (! $encoded || ! is_string($contents) || $contents === '') {
            throw new RuntimeException('Unable to encode the uploaded image.');
        }

        return $contents;
    }
}
