<?php

namespace App\Services\Media;

use App\Models\BlogPost;
use App\Models\Consultant;
use App\Models\CoreValue;
use App\Models\Media;
use App\Models\Page;
use App\Models\PendingRevision;
use App\Models\SiteSetting;
use App\Models\Testimonial;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Finds and clears every place a media item is used (plan §3.6): every
 * foreign key to media(id), plus media ids stored inside pages.structured_content
 * and in pending revisions' proposed values, which the database cannot track.
 */
class MediaUsage
{
    /**
     * Every foreign key to media(id), as "table.column". MediaUsageCoverageTest
     * reads the schema and fails if a foreign key is missing here.
     *
     * versioned: the table carries a version counter (HasVersion), and these
     * query-builder writes skip model events, so they count it themselves.
     *
     * @var array<string, array{model: class-string<Model>, type: string, label: string, field: string, versioned: bool}>
     */
    public const FOREIGN_KEYS = [
        'blog_posts.featured_image_id' => ['model' => BlogPost::class, 'type' => 'blog_post', 'label' => 'title', 'field' => 'Featured image', 'versioned' => true],
        'consultants.photo_id' => ['model' => Consultant::class, 'type' => 'consultant', 'label' => 'name', 'field' => 'Photo', 'versioned' => false],
        'core_values.icon_id' => ['model' => CoreValue::class, 'type' => 'core_value', 'label' => 'title', 'field' => 'Icon', 'versioned' => false],
        'site_settings.media_id' => ['model' => SiteSetting::class, 'type' => 'site_setting', 'label' => 'key', 'field' => 'Setting image', 'versioned' => false],
        'pages.og_image_id' => ['model' => Page::class, 'type' => 'page', 'label' => 'title', 'field' => 'Sharing image', 'versioned' => true],
        'testimonials.photo_id' => ['model' => Testimonial::class, 'type' => 'testimonial', 'label' => 'author_name', 'field' => 'Photo', 'versioned' => false],
    ];

    /**
     * @return list<array{type: string, id: int, label: string, field: string}>
     */
    public function find(Media $media): array
    {
        $usages = [];

        foreach (self::FOREIGN_KEYS as $reference => $spec) {
            $column = explode('.', $reference)[1];

            foreach ($spec['model']::query()->where($column, $media->id)->orderBy('id')->get(['id', $spec['label']]) as $record) {
                $usages[] = ['type' => $spec['type'], 'id' => $record->id, 'label' => (string) $record->{$spec['label']}, 'field' => $spec['field']];
            }
        }

        foreach ($this->pagesUsing($media) as [$page, $locations]) {
            foreach ($locations as $location) {
                $usages[] = ['type' => 'page', 'id' => $page->id, 'label' => $page->title, 'field' => $location];
            }
        }

        foreach ($this->revisionsUsing($media) as [$revision, $locations]) {
            foreach ($locations as $location) {
                $usages[] = [
                    'type' => 'pending_revision',
                    'id' => $revision->id,
                    'label' => (string) ($revision->revisable?->title ?? 'Change #'.$revision->id),
                    'field' => 'Proposed change: '.$location['label'],
                ];
            }
        }

        return $usages;
    }

    /**
     * Sets every reference to null. Call inside the delete transaction.
     */
    public function clear(Media $media): void
    {
        foreach (self::FOREIGN_KEYS as $reference => $spec) {
            $column = explode('.', $reference)[1];
            $values = [$column => null] + ($spec['versioned'] ? ['version' => DB::raw('version + 1')] : []);

            $spec['model']::query()->where($column, $media->id)->update($values);
        }

        foreach ($this->pagesUsing($media) as [$page]) {
            $page->structured_content = collect($page->structured_content)
                ->map(function ($block) use ($media) {
                    foreach ((array) ($block['data'] ?? []) as $key => $value) {
                        if ($this->isReference($key, $value, $media)) {
                            $block['data'][$key] = null;
                        }
                    }

                    return $block;
                })
                ->all();
            $page->save();
        }

        // A pending edit that proposes this image: drop the reference from
        // the proposal, and note it so the reviewer sees what was removed.
        foreach ($this->revisionsUsing($media, lock: true) as [$revision, $locations]) {
            $changes = (array) $revision->changes;
            $removed = (array) ($changes[PendingRevision::MEDIA_REMOVED] ?? []);

            foreach ($locations as $location) {
                if ($location['block'] === null) {
                    unset($changes[$location['key']]);
                } else {
                    unset($changes['structured_content'][$location['block']]['data'][$location['key']]);
                }
                $removed[] = ['field' => $location['label'], 'file_name' => $media->file_name];
            }

            $changes[PendingRevision::MEDIA_REMOVED] = $removed;
            $revision->changes = $changes;
            $revision->save();
        }
    }

    /**
     * Pages are few, so they are scanned in PHP: JSON text differs between
     * MySQL (normalised with spaces) and SQLite, making a LIKE match unreliable.
     *
     * @return list<array{Page, list<string>}>
     */
    private function pagesUsing(Media $media): array
    {
        $found = [];

        foreach (Page::whereNotNull('structured_content')->lazyById(100, 'id') as $page) {
            $locations = [];

            foreach ((array) $page->structured_content as $index => $block) {
                foreach ((array) ($block['data'] ?? []) as $key => $value) {
                    if ($this->isReference($key, $value, $media)) {
                        $locations[] = sprintf('Section %d (%s): %s', $index + 1, $block['type'] ?? 'unknown', $key);
                    }
                }
            }

            if ($locations !== []) {
                $found[] = [$page, $locations];
            }
        }

        return $found;
    }

    /**
     * Pending revisions whose proposed values point at $media: a proposed
     * featured or sharing image (the media foreign keys of the revisable
     * table), or a *_media_id inside proposed page sections.
     *
     * @return list<array{PendingRevision, list<array{key: string, block: ?int, label: string}>}>
     */
    private function revisionsUsing(Media $media, bool $lock = false): array
    {
        $found = [];

        $revisions = PendingRevision::query()->pending()->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get();
        $revisions->load('revisable');

        foreach ($revisions as $revision) {
            $changes = $revision->proposedChanges();
            $locations = [];

            foreach (self::FOREIGN_KEYS as $reference => $spec) {
                $column = explode('.', $reference)[1];
                if ($spec['type'] === $revision->revisable_type && is_numeric($changes[$column] ?? null) && (int) $changes[$column] === $media->id) {
                    $locations[] = ['key' => $column, 'block' => null, 'label' => strtolower($spec['field'])];
                }
            }

            foreach ((array) ($changes['structured_content'] ?? []) as $index => $block) {
                foreach ((array) ($block['data'] ?? []) as $key => $value) {
                    if ($this->isReference($key, $value, $media)) {
                        $locations[] = ['key' => (string) $key, 'block' => $index, 'label' => sprintf('section %d (%s) image', $index + 1, $block['type'] ?? 'unknown')];
                    }
                }
            }

            if ($locations !== []) {
                $found[] = [$revision, $locations];
            }
        }

        return $found;
    }

    private function isReference(int|string $key, mixed $value, Media $media): bool
    {
        return str_ends_with((string) $key, '_media_id') && is_numeric($value) && (int) $value === $media->id;
    }
}
