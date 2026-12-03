<?php

namespace Tests\Feature\Database;

use App\Models\Media;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Stage 25 adds remote_id, remote_version and resource_type to media. It must
 * be safe on a table that already holds local uploads.
 */
class MediaRemoteColumnsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_03_000001_add_remote_storage_columns_to_media_table.php');
    }

    public function test_it_is_safe_on_a_table_that_already_has_rows(): void
    {
        $migration = $this->migration();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('media', 'remote_id'));

        $uploader = User::factory()->withRole('administrator')->create();
        foreach (['a', 'b'] as $name) {
            DB::table('media')->insert([
                'disk' => 'public', 'file_name' => "{$name}.jpg", 'storage_path' => "media/2026/01/{$name}.jpg",
                'mime_type' => 'image/jpeg', 'size' => 10, 'width' => 1, 'height' => 1, 'alt_text' => $name,
                'uploader_id' => $uploader->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $migration->up();

        $this->assertTrue(Schema::hasColumns('media', ['remote_id', 'remote_version', 'resource_type']));
        $rows = Media::orderBy('id')->get();
        $this->assertSame(['media/2026/01/a.jpg', 'media/2026/01/b.jpg'], $rows->pluck('storage_path')->all());
        $this->assertSame([null, null], $rows->pluck('remote_id')->all());
        $this->assertSame(['public', 'public'], $rows->pluck('disk')->all());
    }

    public function test_remote_ids_are_unique_per_resource_type_and_nulls_never_collide(): void
    {
        Media::factory()->count(2)->create();
        $this->assertSame(2, Media::whereNull('remote_id')->count());

        Media::factory()->create(['disk' => 'cloudinary', 'remote_id' => 'media/2026/12/x', 'resource_type' => 'image', 'remote_version' => 1]);
        Media::factory()->create(['disk' => 'cloudinary', 'remote_id' => 'media/2026/12/x', 'resource_type' => 'raw', 'remote_version' => 1]);

        $this->expectException(UniqueConstraintViolationException::class);
        Media::factory()->create(['disk' => 'cloudinary', 'remote_id' => 'media/2026/12/x', 'resource_type' => 'image', 'remote_version' => 2]);
    }

    public function test_it_rolls_back_cleanly(): void
    {
        Media::factory()->create(['disk' => 'cloudinary', 'remote_id' => 'media/2026/12/y', 'resource_type' => 'image', 'remote_version' => 3]);

        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('media', 'remote_id'));
        $this->assertSame(1, DB::table('media')->count());

        $this->migration()->up();
    }
}
