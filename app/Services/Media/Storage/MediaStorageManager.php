<?php

namespace App\Services\Media\Storage;

use App\Models\Media;
use InvalidArgumentException;

/**
 * Picks the MediaStorage driver: MEDIA_DISK for new uploads, and each row's
 * own `disk` for everything else, so rows stored before a switch keep
 * resolving. Drivers are built on first use.
 */
class MediaStorageManager
{
    /** @var array<string, MediaStorage> */
    private array $drivers = [];

    /**
     * @param  array<string, callable(): MediaStorage>  $factories  keyed by driver name
     */
    public function __construct(private array $factories, private string $default) {}

    /** The driver new uploads go to (MEDIA_DISK). */
    public function default(): MediaStorage
    {
        return $this->disk($this->default);
    }

    public function disk(string $name): MediaStorage
    {
        if (! isset($this->factories[$name])) {
            throw new InvalidArgumentException("Unknown media disk [{$name}].");
        }

        return $this->drivers[$name] ??= ($this->factories[$name])();
    }

    public function for(Media $media): MediaStorage
    {
        return $this->disk($media->disk);
    }

    public function url(Media $media): string
    {
        return $this->for($media)->url(StoredFile::fromMedia($media));
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->factories);
    }
}
