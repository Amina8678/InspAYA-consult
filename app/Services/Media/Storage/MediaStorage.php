<?php

namespace App\Services\Media\Storage;

use Illuminate\Http\UploadedFile;

/**
 * Where uploaded media files live. MediaLibrary is the only writer; every
 * URL goes through url(). Each media row records its own `disk` (this
 * driver's name()), so rows keep resolving after MEDIA_DISK changes.
 */
interface MediaStorage
{
    /** The value stored in media.disk for files this driver holds. */
    public function name(): string;

    /**
     * Null when this driver can store the (already inspected) type, else a
     * message for the person uploading.
     */
    public function unsupportedMessage(string $mimeType): ?string;

    /**
     * Store an inspected upload under $path (media/YYYY/MM/<uuid>.<ext>).
     *
     * @throws \Throwable when the file could not be stored
     */
    public function put(UploadedFile $file, string $path, string $mimeType): StoredFile;

    /** Absolute public URL of a stored file. */
    public function url(StoredFile $file): string;

    /**
     * Remove a stored file. A file that is already gone is not an error.
     *
     * @throws \Throwable when the file could not be removed
     */
    public function delete(StoredFile $file): void;

    public function exists(StoredFile $file): bool;

    /**
     * Every file this driver holds under media/, for media:check.
     *
     * @return iterable<StoredFile>
     */
    public function all(): iterable;
}
