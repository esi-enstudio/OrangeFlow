<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class AvatarService
{
    private const MAX_DIMENSION = 512;

    public function __construct(private readonly SquareImageProcessor $images) {}

    public function store(User $user, UploadedFile $file): void
    {
        $contents = $this->images->toWebp($file, self::MAX_DIMENSION);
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

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('filesystems.avatar_disk', 'public'));
    }
}
