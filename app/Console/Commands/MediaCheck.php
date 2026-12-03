<?php

namespace App\Console\Commands;

use App\Models\Media;
use App\Services\Media\Storage\CloudinaryStorage;
use App\Services\Media\Storage\LocalPublicStorage;
use App\Services\Media\Storage\MediaStorageManager;
use App\Services\Media\Storage\StoredFile;
use Illuminate\Console\Command;
use Throwable;

/**
 * Read-only: compares media rows with the files each storage driver holds
 * under media/. Reports rows whose file is missing and files no row points
 * to (left behind by a failed delete or an interrupted upload). Changes
 * nothing; exits 1 when it finds a problem.
 */
class MediaCheck extends Command
{
    protected $signature = 'media:check';

    protected $description = 'List media rows with missing files and stored files no row uses (read-only)';

    public function handle(MediaStorageManager $storage): int
    {
        $problems = [];

        /** @var array<string, array<string, int>> disk => file key => media id */
        $rows = [];
        foreach (Media::query()->orderBy('id')->lazy(500) as $media) {
            $file = StoredFile::fromMedia($media);

            if (! in_array($media->disk, $storage->names(), true)) {
                $problems[] = "Media #{$media->id} is on unknown disk \"{$media->disk}\".";

                continue;
            }
            if ($media->disk === CloudinaryStorage::NAME && blank($media->remote_id)) {
                $problems[] = "Media #{$media->id} is on Cloudinary but has no remote_id.";

                continue;
            }

            $rows[$media->disk][self::key($file)] = $media->id;
        }

        foreach ($this->disksToScan($rows) as $disk) {
            try {
                $held = [];
                foreach ($storage->disk($disk)->all() as $file) {
                    $held[self::key($file)] = $file;
                }
            } catch (Throwable $e) {
                $problems[] = "Could not list the {$disk} disk: ".$e->getMessage();

                continue;
            }

            foreach ($rows[$disk] ?? [] as $key => $id) {
                isset($held[$key]) || $problems[] = "Media #{$id}: file missing on {$disk} ({$key}).";
            }
            foreach ($held as $key => $file) {
                isset($rows[$disk][$key]) || $problems[] = "Orphan file on {$disk}: {$key} (no media row uses it).";
            }
        }

        if ($problems === []) {
            $this->components->info('Media check passed: every row has its file and every file has a row.');

            return self::SUCCESS;
        }

        $this->components->error(count($problems).' media problem(s):');
        foreach ($problems as $problem) {
            $this->line('  - '.$problem);
        }

        return self::FAILURE;
    }

    /**
     * The local disk always; Cloudinary when it is configured or rows use it
     * (without credentials, listing it then reports the problem).
     *
     * @param  array<string, array<string, int>>  $rows
     * @return list<string>
     */
    private function disksToScan(array $rows): array
    {
        $disks = [LocalPublicStorage::NAME];

        if (isset($rows[CloudinaryStorage::NAME])
            || config('inspaya.media.disk') === CloudinaryStorage::NAME
            || filled(config('inspaya.media.cloudinary.url'))) {
            $disks[] = CloudinaryStorage::NAME;
        }

        return $disks;
    }

    /** How a file is identified on its disk: the path locally, type and public_id on Cloudinary. */
    private static function key(StoredFile $file): string
    {
        return $file->disk === CloudinaryStorage::NAME
            ? ($file->resourceType === 'raw' ? 'raw' : 'image').':'.$file->remoteId
            : $file->storagePath;
    }
}
