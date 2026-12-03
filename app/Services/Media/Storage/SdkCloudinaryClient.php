<?php

namespace App\Services\Media\Storage;

use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Cloudinary;
use Cloudinary\Configuration\Configuration;
use Cloudinary\Configuration\UrlConfig;
use RuntimeException;

/**
 * CloudinaryClient on the official SDK. Credentials come only from
 * CLOUDINARY_URL (cloudinary://<key>:<secret>@<cloud name>), read through
 * config/inspaya.php. The SDK is created on first use, so a missing URL only
 * fails where Cloudinary is actually needed (launch:check reports it first).
 */
class SdkCloudinaryClient implements CloudinaryClient
{
    private ?Cloudinary $sdk = null;

    public function __construct(private readonly ?string $url) {}

    public function upload(string $localPath, string $publicId, string $resourceType): array
    {
        $response = $this->sdk()->uploadApi()->upload($localPath, [
            'public_id' => $publicId,
            'resource_type' => $resourceType,
            'type' => 'upload',
            'overwrite' => false,
            'unique_filename' => false,
            'use_filename' => false,
        ]);

        return [
            'public_id' => (string) $response['public_id'],
            'version' => (int) $response['version'],
            'resource_type' => (string) $response['resource_type'],
        ];
    }

    public function destroy(string $publicId, string $resourceType): bool
    {
        $response = $this->sdk()->uploadApi()->destroy($publicId, [
            'resource_type' => $resourceType,
            'type' => 'upload',
            'invalidate' => true,
        ]);

        return in_array($response['result'] ?? null, ['ok', 'not found'], true);
    }

    public function exists(string $publicId, string $resourceType): bool
    {
        try {
            $this->sdk()->adminApi()->asset($publicId, ['resource_type' => $resourceType, 'type' => 'upload']);

            return true;
        } catch (NotFound) {
            return false;
        }
    }

    public function url(string $publicId, string $resourceType, int $version): string
    {
        $asset = $resourceType === 'raw' ? $this->sdk()->raw($publicId) : $this->sdk()->image($publicId);

        return (string) $asset->version($version)->toUrl();
    }

    public function list(string $prefix, string $resourceType): iterable
    {
        $cursor = null;

        do {
            $response = $this->sdk()->adminApi()->assets(array_filter([
                'resource_type' => $resourceType,
                'type' => 'upload',
                'prefix' => $prefix,
                'max_results' => 500,
                'next_cursor' => $cursor,
            ]));

            foreach ($response['resources'] ?? [] as $resource) {
                yield [
                    'public_id' => (string) $resource['public_id'],
                    'version' => (int) $resource['version'],
                    'resource_type' => (string) $resource['resource_type'],
                ];
            }

            $cursor = $response['next_cursor'] ?? null;
        } while ($cursor !== null);
    }

    private function sdk(): Cloudinary
    {
        if ($this->url === null || $this->url === '') {
            throw new RuntimeException('Cloudinary is not configured: set CLOUDINARY_URL.');
        }

        if ($this->sdk === null) {
            // Plain delivery URLs: no SDK analytics query string (?_a=...).
            $configuration = new Configuration($this->url);
            $configuration->url->setUrlConfig(UrlConfig::ANALYTICS, false);
            $this->sdk = new Cloudinary($configuration);
        }

        return $this->sdk;
    }
}
