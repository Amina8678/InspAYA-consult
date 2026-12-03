<?php

namespace App\Services\Media\Storage;

use App\Models\Media;

/**
 * Where one stored file lives: the media row's storage columns, without the
 * rest of the row. Returned by MediaStorage::put() and passed back to
 * url(), delete() and exists().
 */
final readonly class StoredFile
{
    public function __construct(
        public string $disk,
        public string $storagePath,
        public ?string $remoteId = null,
        public ?int $remoteVersion = null,
        public ?string $resourceType = null,
    ) {}

    public static function fromMedia(Media $media): self
    {
        return new self(
            $media->disk,
            $media->storage_path,
            $media->remote_id,
            $media->remote_version,
            $media->resource_type,
        );
    }

    /**
     * The media columns to write for this file.
     *
     * @return array{disk: string, storage_path: string, remote_id: ?string, remote_version: ?int, resource_type: ?string}
     */
    public function attributes(): array
    {
        return [
            'disk' => $this->disk,
            'storage_path' => $this->storagePath,
            'remote_id' => $this->remoteId,
            'remote_version' => $this->remoteVersion,
            'resource_type' => $this->resourceType,
        ];
    }

    /**
     * Identifies the file for logs and media:check (never a secret).
     *
     * @return array<string, string|int|null>
     */
    public function describe(): array
    {
        return array_filter($this->attributes(), fn ($value) => $value !== null);
    }
}
