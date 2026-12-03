<?php

namespace App\Services\Media\Storage;

use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Cloudinary, through the official SDK (CloudinaryClient).
 *
 * Images are uploaded as resource type "image" and PDFs as "raw". The
 * public_id is the logical path (media/YYYY/MM/<uuid>.<ext>, also kept in
 * storage_path): without the extension for images, since Cloudinary adds the
 * format itself, and with it for raw files. Uploads never overwrite, and
 * every URL is pinned to the uploaded version.
 *
 * PDFs are refused unless MEDIA_CLOUDINARY_PDFS is true: new Cloudinary
 * accounts block PDF delivery until it is allowed in the account's security
 * settings (check with `php artisan media:cloudinary-probe`).
 */
class CloudinaryStorage implements MediaStorage
{
    public const NAME = 'cloudinary';

    public const PREFIX = 'media/';

    public const PDF_UNAVAILABLE = 'PDF uploads are not available with the current media storage. Upload an image, or ask an administrator.';

    public function __construct(private CloudinaryClient $client, private bool $allowPdfs = false) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function unsupportedMessage(string $mimeType): ?string
    {
        if (str_starts_with($mimeType, 'image/')) {
            return null;
        }

        return $mimeType === 'application/pdf' && $this->allowPdfs ? null : self::PDF_UNAVAILABLE;
    }

    public function put(UploadedFile $file, string $path, string $mimeType): StoredFile
    {
        if (($message = $this->unsupportedMessage($mimeType)) !== null) {
            throw new RuntimeException($message);
        }

        $resourceType = str_starts_with($mimeType, 'image/') ? 'image' : 'raw';
        $uploaded = $this->client->upload($file->getRealPath(), self::publicId($path, $resourceType), $resourceType);

        return new StoredFile(self::NAME, $path, $uploaded['public_id'], $uploaded['version'], $uploaded['resource_type']);
    }

    public function url(StoredFile $file): string
    {
        return $this->client->url($this->remoteId($file), $this->resourceType($file), (int) $file->remoteVersion);
    }

    public function delete(StoredFile $file): void
    {
        if (! $this->client->destroy($this->remoteId($file), $this->resourceType($file))) {
            throw new RuntimeException('Cloudinary did not delete '.json_encode($file->describe()).'.');
        }
    }

    public function exists(StoredFile $file): bool
    {
        return $this->client->exists($this->remoteId($file), $this->resourceType($file));
    }

    public function all(): iterable
    {
        foreach (['image', 'raw'] as $resourceType) {
            foreach ($this->client->list(self::PREFIX, $resourceType) as $asset) {
                yield new StoredFile(self::NAME, $asset['public_id'], $asset['public_id'], $asset['version'], $asset['resource_type']);
            }
        }
    }

    /** The public_id for a logical path: images drop the extension, raw files keep it. */
    public static function publicId(string $path, string $resourceType): string
    {
        return $resourceType === 'image' ? (string) preg_replace('/\.[A-Za-z0-9]+$/', '', $path) : $path;
    }

    private function remoteId(StoredFile $file): string
    {
        if ($file->remoteId === null || $file->remoteId === '') {
            throw new RuntimeException('Media row on the cloudinary disk has no remote_id: '.json_encode($file->describe()).'.');
        }

        return $file->remoteId;
    }

    private function resourceType(StoredFile $file): string
    {
        return $file->resourceType === 'raw' ? 'raw' : 'image';
    }
}
