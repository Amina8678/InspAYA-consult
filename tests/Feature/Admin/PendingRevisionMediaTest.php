<?php

namespace Tests\Feature\Admin;

use App\Enums\PendingRevisionStatus;
use App\Models\AuditLog;
use App\Models\BlogPost;
use App\Models\Category;
use App\Models\Media;
use App\Models\Page;
use App\Models\PendingRevision;
use App\Models\Tag;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A pending revision can propose an image (or category, or tag) that is
 * deleted before it is reviewed. Deleting media takes the reference out of
 * the proposal; anything else that has gone missing is refused with a clear
 * message instead of a 500.
 */
class PendingRevisionMediaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('public');
    }

    private function as(string $role): User
    {
        $user = User::factory()->withRole($role)->create();
        $this->actingAs($user);

        return $user;
    }

    private function pendingFor(Page|BlogPost $record, array $changes): PendingRevision
    {
        return PendingRevision::factory()->create([
            'revisable_type' => $record->getMorphClass(), 'revisable_id' => $record->id,
            'submitted_by' => User::factory()->withRole('editor')->create()->id,
            'changes' => $changes,
            'base_version' => $record->version,
        ]);
    }

    private function deleteMedia(Media $media): void
    {
        $this->delete(route('admin.media.destroy', $media), ['confirm' => '1'])
            ->assertRedirect(route('admin.media.index'));
    }

    // Deleting media clears it from pending proposals ----------------------

    public function test_the_media_delete_page_lists_a_pending_revision_that_proposes_the_image(): void
    {
        $media = Media::factory()->create();
        $post = BlogPost::factory()->published()->create(['title' => 'Live post']);
        $this->pendingFor($post, ['title' => 'Live post v2', 'featured_image_id' => $media->id]);
        $this->as('super-admin');

        $this->get(route('admin.media.delete', $media))->assertOk()
            ->assertSee('used in 1 place')
            ->assertSee('Live post')
            ->assertSee('Proposed change: featured image');
    }

    public function test_deleting_a_proposed_featured_image_removes_it_from_the_revision_and_tells_the_reviewer(): void
    {
        $media = Media::factory()->create(['file_name' => 'proposed.jpg']);
        $post = BlogPost::factory()->published()->create(['title' => 'Live post']);
        $revision = $this->pendingFor($post, ['title' => 'Live post v2', 'featured_image_id' => $media->id]);
        $untouched = $this->pendingFor(BlogPost::factory()->published()->create(), ['title' => 'Other']);
        $this->as('administrator');

        $this->deleteMedia($media);

        $revision->refresh();
        $this->assertSame(['title' => 'Live post v2'], $revision->proposedChanges());
        $this->assertEquals([['field' => 'featured image', 'file_name' => 'proposed.jpg']], $revision->removedMedia());
        $this->assertSame(PendingRevisionStatus::Pending, $revision->status);
        $this->assertEquals(['title' => 'Other'], $untouched->fresh()->changes);

        $log = AuditLog::firstWhere('action', 'deleted');
        // assertEquals, not assertContains: MySQL's JSON type reorders keys.
        $this->assertEquals(
            [['type' => 'pending_revision', 'id' => $revision->id, 'label' => 'Live post', 'field' => 'Proposed change: featured image']],
            array_values(array_filter($log->old_values['cleared_usages'], fn ($u) => $u['type'] === 'pending_revision')),
        );

        $this->get(route('admin.content-approvals.show', $revision))->assertOk()
            ->assertSee('An image this change proposed was deleted from the media library.')
            ->assertSee('Featured image: proposed.jpg')
            ->assertDontSee('_media_removed');

        $this->post(route('admin.content-approvals.approve', $revision))
            ->assertRedirect(route('admin.content-approvals.index'));
        $this->assertSame('Live post v2', $post->fresh()->title);
        $this->assertNull($post->fresh()->featured_image_id);
        $this->assertArrayNotHasKey('_media_removed', AuditLog::firstWhere('action', 'revision_approved')->new_values);
    }

    public function test_deleting_a_proposed_sharing_image_and_section_image_keeps_the_rest_of_the_proposal(): void
    {
        $media = Media::factory()->create(['file_name' => 'hero.jpg']);
        $page = Page::factory()->published()->create(['slug' => 'about', 'title' => 'About']);
        $revision = $this->pendingFor($page, [
            'title' => 'About us',
            'og_image_id' => $media->id,
            'structured_content' => [
                ['type' => 'hero', 'data' => ['heading' => 'Welcome', 'background_media_id' => $media->id]],
                ['type' => 'text', 'data' => ['body' => 'Body copy']],
            ],
        ]);
        $this->as('super-admin');

        $this->deleteMedia($media);

        $changes = $revision->fresh()->proposedChanges();
        $this->assertArrayNotHasKey('og_image_id', $changes);
        $this->assertEquals(['heading' => 'Welcome'], $changes['structured_content'][0]['data']);
        $this->assertSame('Body copy', $changes['structured_content'][1]['data']['body']);
        $this->assertSame(['sharing image', 'section 1 (hero) image'], array_column($revision->fresh()->removedMedia(), 'field'));

        $this->post(route('admin.content-approvals.approve', $revision))->assertSessionHasNoErrors();
        $this->assertSame('About us', $page->fresh()->title);
        $this->assertSame('Welcome', $page->fresh()->structured_content[0]['data']['heading']);
    }

    public function test_approved_and_rejected_revisions_are_left_alone(): void
    {
        $media = Media::factory()->create();
        $post = BlogPost::factory()->published()->create();
        $approved = PendingRevision::factory()->approved()->create([
            'revisable_type' => $post->getMorphClass(), 'revisable_id' => $post->id,
            'changes' => ['featured_image_id' => $media->id],
        ]);
        $this->as('super-admin');

        $this->deleteMedia($media);

        $this->assertEquals(['featured_image_id' => $media->id], $approved->fresh()->changes);
    }

    // apply() refuses missing references instead of failing ----------------

    public function test_approving_a_revision_whose_image_no_longer_exists_is_a_clear_error_not_a_500(): void
    {
        $post = BlogPost::factory()->published()->create(['title' => 'Live post']);
        // Written around MediaUsage, as data from before this check would be.
        $revision = $this->pendingFor($post, ['title' => 'Changed', 'featured_image_id' => 999999]);
        $this->as('administrator');

        $this->post(route('admin.content-approvals.approve', $revision))
            ->assertRedirect(route('admin.content-approvals.show', $revision))
            ->assertSessionHasErrors('approve');
        $this->assertStringContainsString('An image this change uses has been deleted', session('errors')->first('approve'));

        $this->assertSame('Live post', $post->fresh()->title);
        $this->assertSame(PendingRevisionStatus::Pending, $revision->fresh()->status);
    }

    public function test_a_missing_section_image_or_a_pdf_in_an_image_field_is_refused_too(): void
    {
        $page = Page::factory()->published()->create(['slug' => 'about', 'title' => 'About']);
        $pdf = Media::factory()->pdf()->create();
        $missingSection = $this->pendingFor($page, ['structured_content' => [['type' => 'hero', 'data' => ['background_media_id' => 999999]]]]);
        $this->as('administrator');

        $this->post(route('admin.content-approvals.approve', $missingSection))->assertSessionHasErrors('approve');
        $missingSection->update(['status' => PendingRevisionStatus::Rejected]);

        $pdfAsImage = $this->pendingFor($page->fresh(), ['og_image_id' => $pdf->id]);
        $this->post(route('admin.content-approvals.approve', $pdfAsImage))->assertSessionHasErrors('approve');

        $this->assertNull($page->fresh()->og_image_id);
        $this->assertEquals($page->structured_content, $page->fresh()->structured_content);
        $this->assertSame(1, $page->fresh()->version);
    }

    public function test_a_deleted_category_is_caught_as_a_foreign_key_error_not_a_500(): void
    {
        $post = BlogPost::factory()->published()->create(['title' => 'Live post']);
        $category = Category::factory()->create();
        $revision = $this->pendingFor($post, ['title' => 'Changed', 'category_id' => $category->id]);
        $category->delete();
        $this->as('administrator');

        $this->post(route('admin.content-approvals.approve', $revision))
            ->assertRedirect(route('admin.content-approvals.show', $revision))
            ->assertSessionHasErrors('approve');
        $this->assertStringContainsString('(an image, category or tag) has been deleted', session('errors')->first('approve'));

        $this->assertSame('Live post', $post->fresh()->title);
        $this->assertSame(1, $post->fresh()->version);
        $this->assertSame(PendingRevisionStatus::Pending, $revision->fresh()->status);
    }

    public function test_a_deleted_tag_is_caught_and_nothing_is_half_applied(): void
    {
        $post = BlogPost::factory()->published()->create(['title' => 'Live post']);
        $tag = Tag::factory()->create();
        $revision = $this->pendingFor($post, ['title' => 'Changed', 'tags' => [$tag->id]]);
        $tag->delete();
        $this->as('administrator');

        $this->post(route('admin.content-approvals.approve', $revision))->assertSessionHasErrors('approve');

        // The title save ran before the tag sync failed; the rollback undoes it.
        $this->assertSame('Live post', $post->fresh()->title);
        $this->assertSame(1, $post->fresh()->version);
        $this->assertSame([], $post->fresh()->tags()->pluck('tags.id')->all());
        $this->assertSame(PendingRevisionStatus::Pending, $revision->fresh()->status);
    }
}
