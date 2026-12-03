<?php

namespace Tests\Feature\Media;

use App\Models\AuditLog;
use App\Models\BlogPost;
use App\Models\Consultant;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\MediaLibrary;
use App\Services\Media\Storage\CloudinaryClient;
use App\Services\Media\Storage\CloudinaryStorage;
use App\Services\Media\Storage\MediaStorageManager;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\FakeCloudinaryClient;
use Tests\TestCase;

/**
 * Order of operations between the media row and the stored file: upload
 * first, then the row; a failed row deletes the new file; an old file is
 * deleted only after the row change commits, and a failed delete is logged.
 */
class MediaLibraryStorageTest extends TestCase
{
    use RefreshDatabase;

    private FakeCloudinaryClient $cloudinary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('public');
        $this->cloudinary = $this->app->make(CloudinaryClient::class);
    }

    private function useCloudinary(bool $pdfs = false): void
    {
        config(['inspaya.media.disk' => 'cloudinary', 'inspaya.media.cloudinary.pdfs' => $pdfs]);
        $this->app->forgetInstance(MediaStorageManager::class);
        $this->app->forgetInstance(MediaLibrary::class);

        // Routes keep their controller (and its MediaLibrary) once resolved.
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->controller = null;
        }
    }

    private function editor(): User
    {
        $user = User::factory()->withRole('editor')->create();
        $this->actingAs($user);

        return $user;
    }

    private function upload(UploadedFile $file, array $extra = [])
    {
        return $this->from(route('admin.media.index'))
            ->post(route('admin.media.store'), ['file' => $file] + $extra);
    }

    private static function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('Brochure.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");
    }

    // Store ------------------------------------------------------------------

    public function test_cloudinary_upload_records_the_remote_asset_and_audits(): void
    {
        $this->useCloudinary();
        $this->editor();

        $this->upload(UploadedFile::fake()->image('Team.jpg', 30, 20), ['alt_text' => 'Team'])
            ->assertSessionHasNoErrors();

        $media = Media::sole();
        $this->assertSame('cloudinary', $media->disk);
        $this->assertMatchesRegularExpression('~^media/\d{4}/\d{2}/[0-9a-f-]{36}\.jpg$~', $media->storage_path);
        $this->assertSame(CloudinaryStorage::publicId($media->storage_path, 'image'), $media->remote_id);
        $this->assertSame('image', $media->resource_type);
        $this->assertNotNull($media->remote_version);
        $this->assertTrue($this->cloudinary->has($media->remote_id));
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame('cloudinary', AuditLog::sole()->new_values['disk']);
    }

    public function test_pdfs_are_refused_on_cloudinary_unless_enabled(): void
    {
        $this->useCloudinary(pdfs: false);
        $this->editor();

        $this->upload(self::pdf())->assertSessionHasErrors(['file' => CloudinaryStorage::PDF_UNAVAILABLE]);
        $this->assertSame(0, Media::count());
        $this->assertSame([], $this->cloudinary->assets);
    }

    public function test_pdfs_are_stored_as_raw_on_cloudinary_when_enabled(): void
    {
        $this->useCloudinary(pdfs: true);
        $this->editor();

        $this->upload(self::pdf())->assertSessionHasNoErrors();
        $this->assertSame('raw', Media::sole()->resource_type);
        $this->assertStringEndsWith('.pdf', Media::sole()->remote_id);
    }

    public function test_a_failed_upload_is_a_validation_error_and_writes_nothing(): void
    {
        $this->useCloudinary();
        $this->editor();
        $this->cloudinary->failUpload = true;

        $this->upload(UploadedFile::fake()->image('a.jpg'), ['alt_text' => 'A'])
            ->assertSessionHasErrors(['file' => MediaLibrary::SAVE_FAILED]);

        $this->assertSame(0, Media::count());
        $this->assertSame(0, AuditLog::count());
    }

    public static function disks(): array
    {
        return ['local' => ['public'], 'cloudinary' => ['cloudinary']];
    }

    #[DataProvider('disks')]
    public function test_a_failed_row_write_deletes_the_uploaded_file(string $disk): void
    {
        if ($disk === 'cloudinary') {
            $this->useCloudinary();
        }
        $user = $this->editor();

        try {
            $this->app->make(MediaLibrary::class)->store(
                UploadedFile::fake()->image('a.jpg'), ['alt_text' => 'A'], $user,
                fn () => throw new RuntimeException('audit failed'),
            );
            $this->fail('The store should have thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('audit failed', $e->getMessage());
        }

        $this->assertSame(0, Media::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], $this->cloudinary->assets);
    }

    // Replace ----------------------------------------------------------------

    public function test_replacing_a_local_file_while_on_cloudinary_moves_the_row_and_removes_the_local_file(): void
    {
        $this->editor();
        $this->upload(UploadedFile::fake()->image('first.jpg'), ['alt_text' => 'x']);
        $media = Media::sole();
        $oldPath = $media->storage_path;
        $post = BlogPost::factory()->create(['featured_image_id' => $media->id]);

        $this->useCloudinary();
        $this->put(route('admin.media.update', $media), ['alt_text' => 'x', 'file' => UploadedFile::fake()->image('second.png')])
            ->assertSessionHasNoErrors();

        $media->refresh();
        $this->assertSame('cloudinary', $media->disk);
        $this->assertTrue($this->cloudinary->has($media->remote_id));
        Storage::disk('public')->assertMissing($oldPath);
        $this->assertSame($media->id, $post->fresh()->featured_image_id);

        $audit = AuditLog::query()->where('action', 'updated')->sole();
        $this->assertSame(['public', 'cloudinary'], [$audit->old_values['disk'], $audit->new_values['disk']]);
    }

    public function test_replacing_a_cloudinary_file_deletes_the_old_asset_after_commit(): void
    {
        $this->useCloudinary();
        $this->editor();
        $this->upload(UploadedFile::fake()->image('first.jpg'), ['alt_text' => 'x']);
        $oldId = Media::sole()->remote_id;

        $this->put(route('admin.media.update', Media::sole()), ['alt_text' => 'x', 'file' => UploadedFile::fake()->image('second.jpg')])
            ->assertSessionHasNoErrors();

        $media = Media::sole();
        $this->assertNotSame($oldId, $media->remote_id);
        $this->assertFalse($this->cloudinary->has($oldId));
        $this->assertTrue($this->cloudinary->has($media->remote_id));
        $this->assertSame(["image:{$oldId}"], $this->cloudinary->destroyed);
    }

    #[DataProvider('disks')]
    public function test_a_failed_replacement_keeps_the_old_file_and_deletes_the_new_one(string $disk): void
    {
        if ($disk === 'cloudinary') {
            $this->useCloudinary();
        }
        $this->editor();
        $this->upload(UploadedFile::fake()->image('first.jpg'), ['alt_text' => 'x']);
        $media = Media::sole();
        $before = $media->only(['disk', 'storage_path', 'remote_id', 'remote_version', 'file_name']);

        try {
            $this->app->make(MediaLibrary::class)->update(
                $media, ['alt_text' => 'y'], UploadedFile::fake()->image('second.png'),
                fn () => throw new RuntimeException('audit failed'),
            );
            $this->fail('The update should have thrown.');
        } catch (RuntimeException) {
        }

        $fresh = Media::sole();
        $this->assertSame($before, $fresh->only(array_keys($before)));
        $this->assertSame('x', $fresh->alt_text);
        if ($disk === 'cloudinary') {
            $this->assertSame([$fresh->remote_id], array_column($this->cloudinary->assets, 'public_id'));
        } else {
            $this->assertSame([$fresh->storage_path], Storage::disk('public')->allFiles());
        }
    }

    // Delete -----------------------------------------------------------------

    public function test_cloudinary_delete_removes_the_row_then_the_asset(): void
    {
        $this->useCloudinary();
        $this->editor();
        $this->upload(UploadedFile::fake()->image('a.jpg'), ['alt_text' => 'x']);
        $media = Media::sole();

        $this->delete(route('admin.media.destroy', $media), ['confirm' => '1'])->assertSessionHasNoErrors();

        $this->assertSame(0, Media::count());
        $this->assertFalse($this->cloudinary->has($media->remote_id));
        $this->assertDatabaseHas('audit_logs', ['action' => 'deleted', 'entity_type' => 'media', 'entity_id' => $media->id]);
    }

    public function test_a_failed_remote_delete_is_logged_and_the_row_stays_deleted(): void
    {
        $this->useCloudinary();
        $this->editor();
        $this->upload(UploadedFile::fake()->image('a.jpg'), ['alt_text' => 'x']);
        $media = Media::sole();
        $this->cloudinary->failDestroy = true;
        Log::spy();

        $this->delete(route('admin.media.destroy', $media), ['confirm' => '1'])
            ->assertRedirect(route('admin.media.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, Media::count());
        $this->assertTrue($this->cloudinary->has($media->remote_id));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => str_contains($message, 'media:check')
            && $context['media_id'] === $media->id
            && $context['file']['remote_id'] === $media->remote_id
            && $context['reason'] === 'deleted');
    }

    public function test_local_and_cloudinary_rows_both_resolve_after_switching(): void
    {
        $this->editor();
        $this->upload(UploadedFile::fake()->image('local.jpg'), ['alt_text' => 'L']);
        $this->useCloudinary();
        $this->upload(UploadedFile::fake()->image('remote.jpg'), ['alt_text' => 'R']);

        $manager = $this->app->make(MediaStorageManager::class);
        [$local, $remote] = Media::orderBy('id')->get()->all();

        $this->assertSame(['public', 'cloudinary'], [$local->disk, $remote->disk]);
        $this->assertStringEndsWith('/storage/'.$local->storage_path, $manager->url($local));
        $this->assertStringStartsWith('https://res.cloudinary.com/', $manager->url($remote));
    }

    public function test_public_and_admin_pages_render_local_and_cloudinary_images_side_by_side(): void
    {
        $local = Media::factory()->create(['disk' => 'public', 'storage_path' => 'media/2026/12/local.jpg', 'alt_text' => 'Local']);
        $remote = Media::factory()->create([
            'disk' => 'cloudinary', 'storage_path' => 'media/2026/12/remote.jpg', 'alt_text' => 'Remote',
            'remote_id' => 'media/2026/12/remote', 'remote_version' => 42, 'resource_type' => 'image',
        ]);
        Consultant::factory()->create(['photo_id' => $local->id]);
        Consultant::factory()->create(['photo_id' => $remote->id]);
        $remoteUrl = 'https://res.cloudinary.com/demo/image/upload/v42/media/2026/12/remote';

        $this->get(route('consultants.index'))->assertOk()
            ->assertSee('/storage/media/2026/12/local.jpg')
            ->assertSee($remoteUrl);

        $this->actingAs(User::factory()->withRole('super-admin')->create());
        foreach (['admin.consultants.index', 'admin.media.index'] as $name) {
            $this->get(route($name))->assertOk()
                ->assertSee('/storage/media/2026/12/local.jpg')
                ->assertSee($remoteUrl);
        }
        $this->get(route('admin.media.edit', $remote))->assertOk()->assertSee($remoteUrl);
    }
}
