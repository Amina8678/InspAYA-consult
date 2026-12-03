<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Models\User;
use App\Services\Media\Storage\MediaStorage;
use App\Services\Media\Storage\MediaStorageManager;
use App\Services\Media\Storage\StoredFile;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores, replaces and deletes media files (FR-ADM-09, NFR-SEC-10).
 *
 * Stored names are random (media/YYYY/MM/<uuid>.<ext>) with the extension
 * taken from the detected type, so a file can never be saved as .php, .html
 * or .svg whatever it was called. The client's file name is kept only as a
 * display label.
 *
 * Files go to the MediaStorage driver MEDIA_DISK names; each row records its
 * own disk. Remote first, then the row: a failed row write deletes the new
 * file, and a file is deleted only after its row change commits.
 */
class MediaLibrary
{
    public const SAVE_FAILED = 'The file could not be saved. Please try again.';

    public function __construct(
        private FileInspector $inspector,
        private MediaUsage $usage,
        private MediaStorageManager $storage,
    ) {}

    /**
     * Inspect, upload to the MEDIA_DISK driver, then write the row. If the
     * row (or $inTransaction, for the audit entry) fails, the uploaded file
     * is deleted again.
     *
     * @param  array{alt_text?: ?string, caption?: ?string}  $meta
     * @param  (Closure(Media): void)|null  $inTransaction
     *
     * @throws ValidationException
     */
    public function store(UploadedFile $file, array $meta, User $uploader, ?Closure $inTransaction = null): Media
    {
        $info = $this->inspector->inspect($file);
        $this->requireAltText($info, $meta['alt_text'] ?? null);

        $storage = $this->storage->default();
        $stored = $this->put($storage, $file, $info);

        try {
            return DB::transaction(function () use ($file, $meta, $uploader, $info, $stored, $inTransaction) {
                $media = new Media([
                    ...$stored->attributes(),
                    'file_name' => $this->displayName($file),
                    'mime_type' => $info['mime_type'],
                    'size' => $info['size'],
                    'width' => $info['width'],
                    'height' => $info['height'],
                    'alt_text' => $meta['alt_text'] ?? null,
                    'caption' => $meta['caption'] ?? null,
                ]);
                $media->uploader()->associate($uploader);
                $media->save();

                if ($inTransaction !== null) {
                    $inTransaction($media);
                }

                return $media;
            });
        } catch (\Throwable $e) {
            $this->discard($storage, $stored, 'store rolled back');

            throw $e;
        }
    }

    /**
     * Update alt text and caption, optionally swapping the file. The media id
     * (and therefore every usage) stays the same. A replacement goes to the
     * MEDIA_DISK driver; the old file is deleted only after the row commits.
     *
     * @param  array{alt_text?: ?string, caption?: ?string}  $meta
     * @param  (Closure(Media): void)|null  $inTransaction
     *
     * @throws ValidationException
     */
    public function update(Media $media, array $meta, ?UploadedFile $replacement = null, ?Closure $inTransaction = null): Media
    {
        $info = $replacement ? $this->inspector->inspect($replacement) : ['image' => str_starts_with($media->mime_type, 'image/')];
        $this->requireAltText($info, $meta['alt_text'] ?? null);

        $storage = $replacement ? $this->storage->default() : null;
        $stored = $replacement ? $this->put($storage, $replacement, $info) : null;

        try {
            $old = DB::transaction(function () use ($media, $meta, $replacement, $info, $stored, $inTransaction) {
                // The locked row, not $media, says which file is current, so
                // two concurrent replacements never leave one orphaned.
                $current = Media::query()->whereKey($media->id)->lockForUpdate()->firstOrFail();

                $media->fill([
                    'alt_text' => $meta['alt_text'] ?? null,
                    'caption' => $meta['caption'] ?? null,
                ]);

                if ($stored !== null) {
                    $media->fill([
                        ...$stored->attributes(),
                        'file_name' => $this->displayName($replacement),
                        'mime_type' => $info['mime_type'],
                        'size' => $info['size'],
                        'width' => $info['width'],
                        'height' => $info['height'],
                    ]);
                }

                $media->save();

                if ($inTransaction !== null) {
                    $inTransaction($media);
                }

                return $stored !== null ? StoredFile::fromMedia($current) : null;
            });
        } catch (\Throwable $e) {
            if ($stored !== null) {
                $this->discard($storage, $stored, 'replace rolled back');
            }

            throw $e;
        }

        if ($old !== null) {
            $this->discardFile($old, $media->id, 'replaced');
        }

        return $media;
    }

    /**
     * Clears every usage (plan §3.6) and deletes the row; after the commit,
     * deletes the file. $inTransaction runs with the cleared usages inside
     * the same database transaction (for the audit entry); if it throws,
     * nothing is deleted. A file that cannot be deleted is logged and left
     * for media:check.
     *
     * @param  (Closure(list<array{type: string, id: int, label: string, field: string}>): void)|null  $inTransaction
     * @return list<array{type: string, id: int, label: string, field: string}> the usages that were cleared
     */
    public function delete(Media $media, ?Closure $inTransaction = null): array
    {
        [$usages, $file] = DB::transaction(function () use ($media, $inTransaction) {
            $current = Media::query()->whereKey($media->id)->lockForUpdate()->firstOrFail();
            $usages = $this->usage->find($media);
            $this->usage->clear($media);
            $media->delete();

            if ($inTransaction !== null) {
                $inTransaction($usages);
            }

            return [$usages, StoredFile::fromMedia($current)];
        });

        $this->discardFile($file, $media->id, 'deleted');

        return $usages;
    }

    /**
     * @param  array{image: bool}  $info
     */
    private function requireAltText(array $info, ?string $altText): void
    {
        if ($info['image'] && trim((string) $altText) === '') {
            throw ValidationException::withMessages([
                'alt_text' => 'Enter alt text describing the image (WCAG 2.2, NFR-ACC-01).',
            ]);
        }
    }

    /**
     * Upload to $storage under media/YYYY/MM/<uuid>.<ext>. A type the driver
     * cannot hold, or a failed upload, becomes a validation error on `file`.
     *
     * @param  array{mime_type: string, extension: string}  $info
     *
     * @throws ValidationException
     */
    private function put(MediaStorage $storage, UploadedFile $file, array $info): StoredFile
    {
        if (($message = $storage->unsupportedMessage($info['mime_type'])) !== null) {
            throw ValidationException::withMessages(['file' => $message]);
        }

        $path = 'media/'.now()->format('Y/m').'/'.Str::uuid()->toString().'.'.$info['extension'];

        try {
            return $storage->put($file, $path, $info['mime_type']);
        } catch (\Throwable $e) {
            report($e);

            throw ValidationException::withMessages(['file' => self::SAVE_FAILED]);
        }
    }

    /** Delete a file whose row has gone or moved on; failures are logged for media:check. */
    private function discardFile(StoredFile $file, int $mediaId, string $reason): void
    {
        try {
            $storage = $this->storage->disk($file->disk);
        } catch (\Throwable $e) {
            $this->logLeftover($file, $mediaId, $reason, $e);

            return;
        }

        $this->discard($storage, $file, $reason, $mediaId);
    }

    private function discard(MediaStorage $storage, StoredFile $file, string $reason, ?int $mediaId = null): void
    {
        try {
            $storage->delete($file);
        } catch (\Throwable $e) {
            $this->logLeftover($file, $mediaId, $reason, $e);
        }
    }

    private function logLeftover(StoredFile $file, ?int $mediaId, string $reason, \Throwable $e): void
    {
        Log::warning('Media file left behind; run `php artisan media:check`.', [
            'reason' => $reason,
            'media_id' => $mediaId,
            'file' => $file->describe(),
            'error' => $e->getMessage(),
        ]);
    }

    /**
     * The client's name, reduced to a harmless label: no directories, no
     * control characters, at most 255 characters.
     */
    private function displayName(UploadedFile $file): string
    {
        $name = basename(str_replace('\\', '/', (string) $file->getClientOriginalName()));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name));

        return Str::limit($name === '' ? 'upload' : $name, 250, '');
    }
}
