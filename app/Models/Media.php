<?php

namespace App\Models;

use App\Models\Concerns\HasAuditTrail;
use App\Services\Media\Storage\MediaStorageManager;
use Database\Factories\MediaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Every foreign key to a media row is SET NULL on delete. Deleting through
 * MediaLibrary::delete() also clears the references the database cannot see
 * (media ids inside pages.structured_content and in pending revisions'
 * proposed changes), via MediaUsage, and lists every usage first.
 */
class Media extends Model
{
    /** @use HasFactory<MediaFactory> */
    use HasAuditTrail, HasFactory;

    protected $table = 'media';

    /**
     * uploader_id is set explicitly from the authenticated user.
     *
     * @var list<string>
     */
    protected $fillable = [
        'disk',
        'file_name',
        'storage_path',
        'remote_id',
        'remote_version',
        'resource_type',
        'mime_type',
        'size',
        'width',
        'height',
        'alt_text',
        'caption',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'remote_version' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    /**
     * Public URL of the file, from the storage driver this row was saved on
     * (its own `disk`, not MEDIA_DISK). The only way views get media URLs.
     */
    public function url(): string
    {
        return app(MediaStorageManager::class)->url($this);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }

    /**
     * @return HasMany<BlogPost, $this>
     */
    public function blogPosts(): HasMany
    {
        return $this->hasMany(BlogPost::class, 'featured_image_id');
    }

    /**
     * @return HasMany<Consultant, $this>
     */
    public function consultants(): HasMany
    {
        return $this->hasMany(Consultant::class, 'photo_id');
    }

    /**
     * @return HasMany<CoreValue, $this>
     */
    public function coreValues(): HasMany
    {
        return $this->hasMany(CoreValue::class, 'icon_id');
    }

    /**
     * @return HasMany<Page, $this>
     */
    public function pagesAsOgImage(): HasMany
    {
        return $this->hasMany(Page::class, 'og_image_id');
    }

    /**
     * @return HasMany<SiteSetting, $this>
     */
    public function siteSettings(): HasMany
    {
        return $this->hasMany(SiteSetting::class);
    }
}
