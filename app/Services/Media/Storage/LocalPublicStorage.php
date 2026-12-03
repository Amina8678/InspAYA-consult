<?php

namespace App\Services\Media\Storage;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The local `public` disk (storage/app/public, served at APP_URL/storage via
 * the storage:link symlink). Used in development, tests and on a VPS.
 */
class LocalPublicStorage implements MediaStorage
{
    public const NAME = 'public';

    public function name(): string
    {
        return self::NAME;
    }

    public function unsupportedMessage(string $mimeType): ?string
    {
        return null;
    }

    public function put(UploadedFile $file, string $path, string $mimeType): StoredFile
    {
        $stored = $this->disk()->putFileAs(dirname($path), $file, basename($path));

        if ($stored === false) {
            throw new RuntimeException("Could not write [{$path}] to the public disk.");
        }

        return new StoredFile(self::NAME, $stored);
    }

    public function url(StoredFile $file): string
    {
        return $this->disk()->url($file->storagePath);
    }

    public function delete(StoredFile $file): void
    {
        if (! $this->disk()->delete($file->storagePath) && $this->disk()->exists($file->storagePath)) {
            throw new RuntimeException("Could not delete [{$file->storagePath}] from the public disk.");
        }
    }

    public function exists(StoredFile $file): bool
    {
        return $this->disk()->exists($file->storagePath);
    }

    public function all(): iterable
    {
        foreach ($this->disk()->allFiles('media') as $path) {
            yield new StoredFile(self::NAME, $path);
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk(self::NAME);
    }
}
