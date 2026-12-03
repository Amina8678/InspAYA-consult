<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\BlogPost;
use App\Models\Media;
use App\Models\Page;
use App\Models\PendingRevision;
use App\Models\User;
use App\Support\AuditLogger;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Deleting a page, post or media file writes its audit entry in the same
 * transaction: if the entry cannot be written, nothing is deleted.
 */
class DeleteAuditAtomicityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('public');
        $this->actingAs(User::factory()->withRole('super-admin')->create());
    }

    private function failDeletedAudit(): void
    {
        $this->partialMock(AuditLogger::class, function ($mock) {
            $mock->shouldReceive('record')->withSomeOfArgs('deleted')->andThrow(new RuntimeException('audit store unavailable'));
        });
        $this->withoutExceptionHandling();
        $this->expectExceptionMessage('audit store unavailable');
    }

    public function test_a_page_delete_and_its_audit_entry_commit_together(): void
    {
        $page = Page::factory()->create(['slug' => 'campaign', 'title' => 'Campaign']);

        $this->delete(route('admin.pages.destroy', $page), ['confirm' => '1'])->assertRedirect();

        $this->assertModelMissing($page);
        $log = AuditLog::where('action', 'deleted')->sole();
        $this->assertSame(['page', $page->id, 'Campaign'], [$log->entity_type, $log->entity_id, $log->old_values['title']]);
    }

    public function test_a_page_is_not_deleted_when_its_audit_entry_fails(): void
    {
        $page = Page::factory()->create(['slug' => 'campaign']);
        $revision = PendingRevision::factory()->create(['revisable_type' => 'page', 'revisable_id' => $page->id]);
        $this->failDeletedAudit();

        try {
            $this->delete(route('admin.pages.destroy', $page), ['confirm' => '1']);
        } finally {
            $this->assertModelExists($page);
            $this->assertModelExists($revision);
        }
    }

    public function test_a_post_is_not_deleted_when_its_audit_entry_fails(): void
    {
        $post = BlogPost::factory()->create();
        $this->failDeletedAudit();

        try {
            $this->delete(route('admin.posts.destroy', $post), ['confirm' => '1']);
        } finally {
            $this->assertModelExists($post);
        }
    }

    public function test_a_post_delete_is_audited(): void
    {
        $post = BlogPost::factory()->create(['title' => 'Old news']);

        $this->delete(route('admin.posts.destroy', $post), ['confirm' => '1'])->assertRedirect(route('admin.posts.index'));

        $this->assertModelMissing($post);
        $this->assertSame('Old news', AuditLog::where('action', 'deleted')->sole()->old_values['title']);
    }

    public function test_a_media_file_its_usages_and_its_row_survive_a_failed_audit_entry(): void
    {
        $this->post(route('admin.media.store'), ['file' => UploadedFile::fake()->image('kept.jpg', 10, 10), 'alt_text' => 'x']);
        $media = Media::sole();
        $post = BlogPost::factory()->create(['featured_image_id' => $media->id]);
        $this->failDeletedAudit();

        try {
            $this->delete(route('admin.media.destroy', $media), ['confirm' => '1']);
        } finally {
            $this->assertModelExists($media);
            $this->assertSame($media->id, $post->fresh()->featured_image_id);
            Storage::disk('public')->assertExists($media->storage_path);
        }
    }
}
