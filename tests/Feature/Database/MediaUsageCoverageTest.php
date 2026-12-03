<?php

namespace Tests\Feature\Database;

use App\Services\Media\MediaUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Deleting a media file must find and clear every row that points at it.
 * The list of foreign keys lives in MediaUsage::FOREIGN_KEYS; this reads the
 * real schema so a new image column cannot be added without being covered.
 */
class MediaUsageCoverageTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_foreign_key_to_media_is_covered_by_media_usage(): void
    {
        $references = [];

        // Only this connection's own schema: on MySQL an unqualified listing
        // returns every database on the server.
        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false) as $table) {
            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                if ($foreignKey['foreign_table'] === 'media' && $foreignKey['foreign_columns'] === ['id']) {
                    $this->assertCount(1, $foreignKey['columns'], "{$table}: composite foreign key to media is not supported by MediaUsage.");
                    $references[] = $table.'.'.$foreignKey['columns'][0];
                }
            }
        }

        // Guard against the introspection itself silently finding nothing.
        $this->assertContains('blog_posts.featured_image_id', $references);

        sort($references);
        $covered = array_keys(MediaUsage::FOREIGN_KEYS);
        sort($covered);

        $this->assertSame($references, $covered, 'MediaUsage::FOREIGN_KEYS must list exactly the foreign keys that reference media(id).');
    }

    public function test_each_covered_column_names_a_real_model_and_label(): void
    {
        foreach (MediaUsage::FOREIGN_KEYS as $reference => $spec) {
            [$table, $column] = explode('.', $reference);
            $model = new $spec['model'];

            $this->assertSame($table, $model->getTable(), $reference);
            $this->assertTrue(Schema::hasColumns($table, [$column, $spec['label']]), $reference);
            $this->assertSame($spec['versioned'], Schema::hasColumn($table, 'version'), "{$reference}: versioned flag must match the table.");
        }
    }
}
