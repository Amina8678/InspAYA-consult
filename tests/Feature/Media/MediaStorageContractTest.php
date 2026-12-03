<?php

namespace Tests\Feature\Media;

use App\Services\Media\Storage\CloudinaryClient;
use App\Services\Media\Storage\CloudinaryStorage;
use App\Services\Media\Storage\LocalPublicStorage;
use App\Services\Media\Storage\MediaStorage;
use App\Services\Media\Storage\MediaStorageManager;
use App\Services\Media\Storage\SdkCloudinaryClient;
use App\Services\Media\Storage\StoredFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\FakeCloudinaryClient;
use Tests\TestCase;

/**
 * Every MediaStorage driver behaves the same way: put, url, exists, all,
 * delete (idempotent). Cloudinary runs against the in-memory fake client.
 */
class MediaStorageContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public static function drivers(): array
    {
        return ['local' => ['public'], 'cloudinary' => ['cloudinary']];
    }

    private function driver(string $name, bool $pdfs = true): MediaStorage
    {
        return $name === 'cloudinary'
            ? new CloudinaryStorage($this->app->make(CloudinaryClient::class), $pdfs)
            : new LocalPublicStorage;
    }

    #[DataProvider('drivers')]
    public function test_put_url_exists_all_and_delete(string $name): void
    {
        $storage = $this->driver($name);
        $file = UploadedFile::fake()->image('photo.jpg', 20, 20);

        $stored = $storage->put($file, 'media/2026/12/abc.jpg', 'image/jpeg');

        $this->assertSame($name, $stored->disk);
        $this->assertSame($name, $storage->name());
        $this->assertSame('media/2026/12/abc.jpg', $stored->storagePath);
        $this->assertTrue($storage->exists($stored));
        $this->assertStringContainsString($name === 'cloudinary' ? 'media/2026/12/abc' : '/storage/media/2026/12/abc.jpg', $storage->url($stored));
        $this->assertCount(1, iterator_to_array($storage->all(), false));

        $storage->delete($stored);

        $this->assertFalse($storage->exists($stored));
        $this->assertCount(0, iterator_to_array($storage->all(), false));

        // Deleting a file that is already gone is not an error.
        $storage->delete($stored);
    }

    #[DataProvider('drivers')]
    public function test_a_stored_file_round_trips_through_the_media_columns(string $name): void
    {
        $storage = $this->driver($name);
        $stored = $storage->put(UploadedFile::fake()->image('p.png'), 'media/2026/12/def.png', 'image/png');

        $again = new StoredFile(...array_values($stored->attributes()));

        $this->assertSame($storage->url($stored), $storage->url($again));
        $this->assertTrue($storage->exists($again));
    }

    public function test_cloudinary_stores_images_without_and_raw_files_with_the_extension(): void
    {
        /** @var FakeCloudinaryClient $client */
        $client = $this->app->make(CloudinaryClient::class);
        $storage = new CloudinaryStorage($client, true);

        $image = $storage->put(UploadedFile::fake()->image('a.webp'), 'media/2026/12/img.webp', 'image/webp');
        $pdf = $storage->put(UploadedFile::fake()->create('a.pdf', 1, 'application/pdf'), 'media/2026/12/doc.pdf', 'application/pdf');

        $this->assertSame(['media/2026/12/img', 'image'], [$image->remoteId, $image->resourceType]);
        $this->assertSame(['media/2026/12/doc.pdf', 'raw'], [$pdf->remoteId, $pdf->resourceType]);
        $this->assertNotNull($image->remoteVersion);
        $this->assertStringContainsString('/raw/upload/v'.$pdf->remoteVersion.'/media/2026/12/doc.pdf', $storage->url($pdf));
        $this->assertTrue($client->has('media/2026/12/doc.pdf', 'raw'));
    }

    public function test_cloudinary_refuses_pdfs_unless_enabled(): void
    {
        $off = $this->driver('cloudinary', pdfs: false);
        $on = $this->driver('cloudinary', pdfs: true);

        $this->assertSame(CloudinaryStorage::PDF_UNAVAILABLE, $off->unsupportedMessage('application/pdf'));
        $this->assertNull($off->unsupportedMessage('image/png'));
        $this->assertNull($on->unsupportedMessage('application/pdf'));
        $this->assertNull((new LocalPublicStorage)->unsupportedMessage('application/pdf'));

        $this->expectException(RuntimeException::class);
        $off->put(UploadedFile::fake()->create('a.pdf', 1, 'application/pdf'), 'media/2026/12/x.pdf', 'application/pdf');
    }

    public function test_cloudinary_delete_failure_throws(): void
    {
        /** @var FakeCloudinaryClient $client */
        $client = $this->app->make(CloudinaryClient::class);
        $storage = $this->driver('cloudinary');
        $stored = $storage->put(UploadedFile::fake()->image('a.jpg'), 'media/2026/12/z.jpg', 'image/jpeg');
        $client->failDestroy = true;

        $this->expectException(RuntimeException::class);
        $storage->delete($stored);
    }

    public function test_cloudinary_rows_need_a_remote_id(): void
    {
        $this->expectException(RuntimeException::class);
        $this->driver('cloudinary')->url(new StoredFile('cloudinary', 'media/2026/12/a.jpg'));
    }

    public function test_the_manager_uses_media_disk_for_new_files_and_the_row_disk_otherwise(): void
    {
        $manager = $this->app->make(MediaStorageManager::class);

        $this->assertSame('public', $manager->default()->name());
        $this->assertSame('cloudinary', $manager->disk('cloudinary')->name());
        $this->assertSame($manager->disk('cloudinary'), $manager->disk('cloudinary'));
        $this->assertSame(['public', 'cloudinary'], $manager->names());

        $this->expectException(InvalidArgumentException::class);
        $manager->disk('s3');
    }

    public function test_media_disk_cloudinary_makes_cloudinary_the_default(): void
    {
        config(['inspaya.media.disk' => 'cloudinary']);
        $this->app->forgetInstance(MediaStorageManager::class);

        $this->assertSame('cloudinary', $this->app->make(MediaStorageManager::class)->default()->name());
    }

    public function test_the_suite_never_gets_the_real_sdk_client(): void
    {
        $this->assertInstanceOf(FakeCloudinaryClient::class, $this->app->make(CloudinaryClient::class));
        $this->assertSame('public', config('inspaya.media.disk'));
        $this->assertEmpty(config('inspaya.media.cloudinary.url'));
    }

    public function test_the_sdk_client_builds_versioned_https_urls_offline(): void
    {
        $client = new SdkCloudinaryClient('cloudinary://123:abc@demo-cloud');

        $this->assertSame('https://res.cloudinary.com/demo-cloud/image/upload/v5/media/2026/12/a', $client->url('media/2026/12/a', 'image', 5));
        $this->assertSame('https://res.cloudinary.com/demo-cloud/raw/upload/v6/media/2026/12/b.pdf', $client->url('media/2026/12/b.pdf', 'raw', 6));
    }

    public function test_the_sdk_client_refuses_to_run_without_a_url(): void
    {
        $this->expectExceptionMessage('CLOUDINARY_URL');
        (new SdkCloudinaryClient(null))->url('x', 'image', 1);
    }
}
