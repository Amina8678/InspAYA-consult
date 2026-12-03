<?php

namespace App\Services\Media\Storage;

/**
 * The few Cloudinary operations the app uses, so CloudinaryStorage can be
 * tested with an in-memory fake instead of the network. The real one is
 * SdkCloudinaryClient (official PHP SDK).
 *
 * $resourceType is Cloudinary's: "image" or "raw".
 */
interface CloudinaryClient
{
    /**
     * Upload a local file under an exact public_id; never overwrites.
     *
     * @return array{public_id: string, version: int, resource_type: string}
     */
    public function upload(string $localPath, string $publicId, string $resourceType): array;

    /** True when the asset is gone afterwards, including when it never existed. */
    public function destroy(string $publicId, string $resourceType): bool;

    public function exists(string $publicId, string $resourceType): bool;

    /** HTTPS delivery URL, pinned to $version. Built locally, no API call. */
    public function url(string $publicId, string $resourceType, int $version): string;

    /**
     * Every uploaded asset of one resource type whose public_id starts with $prefix.
     *
     * @return iterable<array{public_id: string, version: int, resource_type: string}>
     */
    public function list(string $prefix, string $resourceType): iterable;
}
