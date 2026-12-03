<?php

namespace Tests\Feature\Media;

use App\Services\Media\Storage\CloudinaryStorage;
use App\Services\Media\Storage\SdkCloudinaryClient;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Against a real Cloudinary account, through the official SDK. Excluded by
 * default (phpunit.xml); run it by hand with a throwaway account:
 *
 *   CLOUDINARY_URL_TESTING=cloudinary://key:secret@cloud PAO_DISABLE=1 \
 *     vendor/bin/phpunit --group cloudinary-live
 *
 * Files go under media-livetest/, never media/, and are deleted again.
 */
#[Group('cloudinary-live')]
class CloudinaryLiveTest extends TestCase
{
    private CloudinaryStorage $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $url = (string) getenv('CLOUDINARY_URL_TESTING');
        if ($url === '') {
            $this->markTestSkipped('Set CLOUDINARY_URL_TESTING to run the live Cloudinary tests.');
        }

        $this->storage = new CloudinaryStorage(new SdkCloudinaryClient($url), allowPdfs: true);
    }

    public function test_an_image_round_trips(): void
    {
        $stored = $this->storage->put(UploadedFile::fake()->image('live.png', 8, 8), 'media-livetest/'.Str::uuid().'.png', 'image/png');

        try {
            $this->assertSame('image', $stored->resourceType);
            $this->assertNotNull($stored->remoteVersion);
            $this->assertTrue($this->storage->exists($stored));

            $url = $this->storage->url($stored);
            $this->assertStringStartsWith('https://res.cloudinary.com/', $url);
            $this->assertTrue(Http::timeout(20)->get($url)->successful());
        } finally {
            $this->storage->delete($stored);
        }

        $this->assertFalse($this->storage->exists($stored));
        $this->storage->delete($stored); // already gone: not an error
    }

    public function test_a_raw_upload_round_trips(): void
    {
        $pdf = UploadedFile::fake()->createWithContent('live.pdf', "%PDF-1.4\n%%EOF\n");
        $stored = $this->storage->put($pdf, 'media-livetest/'.Str::uuid().'.pdf', 'application/pdf');

        try {
            $this->assertSame('raw', $stored->resourceType);
            $this->assertStringEndsWith('.pdf', (string) $stored->remoteId);
            $this->assertTrue($this->storage->exists($stored));
        } finally {
            $this->storage->delete($stored);
        }

        $this->assertFalse($this->storage->exists($stored));
    }
}
