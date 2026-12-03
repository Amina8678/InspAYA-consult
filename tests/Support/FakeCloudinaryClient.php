<?php

namespace Tests\Support;

use App\Services\Media\Storage\CloudinaryClient;
use RuntimeException;

/**
 * In-memory Cloudinary. TestCase binds it for every test, so the suite never
 * reaches the network; set the fail* flags to simulate API failures.
 */
class FakeCloudinaryClient implements CloudinaryClient
{
    /** @var array<string, array{public_id: string, version: int, resource_type: string, bytes: string}> keyed "type:public_id" */
    public array $assets = [];

    /** @var list<string> "type:public_id" in call order */
    public array $destroyed = [];

    public bool $failUpload = false;

    public bool $failDestroy = false;

    private int $nextVersion = 1700000000;

    public function upload(string $localPath, string $publicId, string $resourceType): array
    {
        if ($this->failUpload) {
            throw new RuntimeException('Fake Cloudinary upload failure.');
        }

        $key = "{$resourceType}:{$publicId}";
        if (isset($this->assets[$key])) {
            throw new RuntimeException("Fake Cloudinary: [{$key}] already exists.");
        }

        $asset = [
            'public_id' => $publicId,
            'version' => $this->nextVersion++,
            'resource_type' => $resourceType,
        ];
        $this->assets[$key] = $asset + ['bytes' => (string) file_get_contents($localPath)];

        return $asset;
    }

    public function destroy(string $publicId, string $resourceType): bool
    {
        if ($this->failDestroy) {
            throw new RuntimeException('Fake Cloudinary destroy failure.');
        }

        $this->destroyed[] = "{$resourceType}:{$publicId}";
        unset($this->assets["{$resourceType}:{$publicId}"]);

        return true;
    }

    public function exists(string $publicId, string $resourceType): bool
    {
        return isset($this->assets["{$resourceType}:{$publicId}"]);
    }

    public function url(string $publicId, string $resourceType, int $version): string
    {
        return "https://res.cloudinary.com/demo/{$resourceType}/upload/v{$version}/{$publicId}";
    }

    public function list(string $prefix, string $resourceType): iterable
    {
        foreach ($this->assets as $asset) {
            if ($asset['resource_type'] === $resourceType && str_starts_with($asset['public_id'], $prefix)) {
                yield ['public_id' => $asset['public_id'], 'version' => $asset['version'], 'resource_type' => $resourceType];
            }
        }
    }

    public function has(string $publicId, string $resourceType = 'image'): bool
    {
        return $this->exists($publicId, $resourceType);
    }
}
