<?php

namespace Tests\Feature\Console;

use App\Console\Commands\CloudinaryProbe;
use App\Models\Media;
use App\Services\Media\Storage\CloudinaryClient;
use App\Services\Media\Storage\MediaStorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeCloudinaryClient;
use Tests\TestCase;

class MediaCheckTest extends TestCase
{
    use RefreshDatabase;

    private FakeCloudinaryClient $cloudinary;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->cloudinary = $this->app->make(CloudinaryClient::class);
    }

    private function localRow(string $path, bool $withFile = true): Media
    {
        $withFile && Storage::disk('public')->put($path, 'x');

        return Media::factory()->create(['disk' => 'public', 'storage_path' => $path]);
    }

    private function remoteRow(string $publicId, string $type = 'image', bool $withAsset = true): Media
    {
        $version = 7;
        if ($withAsset) {
            $version = $this->cloudinary->upload(__FILE__, $publicId, $type)['version'];
        }

        return Media::factory()->create([
            'disk' => 'cloudinary', 'storage_path' => $publicId.($type === 'image' ? '.jpg' : ''),
            'remote_id' => $publicId, 'remote_version' => $version, 'resource_type' => $type,
        ]);
    }

    public function test_it_passes_when_rows_and_files_match_on_both_disks(): void
    {
        config(['inspaya.media.cloudinary.url' => 'cloudinary://k:s@demo']);
        $this->localRow('media/2026/12/a.jpg');
        $this->remoteRow('media/2026/12/b');
        $this->remoteRow('media/2026/12/c.pdf', 'raw');

        $this->artisan('media:check')->expectsOutputToContain('Media check passed')->assertSuccessful();
    }

    public function test_it_reports_missing_files_and_orphans_on_both_disks_and_changes_nothing(): void
    {
        config(['inspaya.media.cloudinary.url' => 'cloudinary://k:s@demo']);
        $missingLocal = $this->localRow('media/2026/12/gone.jpg', withFile: false);
        $missingRemote = $this->remoteRow('media/2026/12/lost', withAsset: false);
        Storage::disk('public')->put('media/2026/12/orphan.jpg', 'x');
        $this->cloudinary->upload(__FILE__, 'media/2026/12/orphan', 'image');
        $this->cloudinary->upload(__FILE__, 'media/2026/12/orphan.pdf', 'raw');
        $this->cloudinary->upload(__FILE__, 'elsewhere/not-ours', 'image');

        $before = [Media::count(), Storage::disk('public')->allFiles(), array_keys($this->cloudinary->assets)];

        $this->artisan('media:check')
            ->expectsOutputToContain("Media #{$missingLocal->id}: file missing on public (media/2026/12/gone.jpg)")
            ->expectsOutputToContain("Media #{$missingRemote->id}: file missing on cloudinary (image:media/2026/12/lost)")
            ->expectsOutputToContain('Orphan file on public: media/2026/12/orphan.jpg')
            ->expectsOutputToContain('Orphan file on cloudinary: image:media/2026/12/orphan')
            ->expectsOutputToContain('Orphan file on cloudinary: raw:media/2026/12/orphan.pdf')
            ->doesntExpectOutputToContain('not-ours')
            ->assertExitCode(1);

        $this->assertSame($before, [Media::count(), Storage::disk('public')->allFiles(), array_keys($this->cloudinary->assets)]);
        $this->assertSame([], $this->cloudinary->destroyed);
    }

    public function test_cloudinary_is_not_listed_when_unused_and_unconfigured(): void
    {
        $this->cloudinary->upload(__FILE__, 'media/2026/12/someone-elses', 'image');
        $this->localRow('media/2026/12/a.jpg');

        $this->artisan('media:check')->assertSuccessful();
    }

    public function test_rows_on_an_unknown_disk_or_without_a_remote_id_are_reported(): void
    {
        $unknown = Media::factory()->create(['disk' => 's3']);
        $noId = Media::factory()->create(['disk' => 'cloudinary', 'remote_id' => null]);

        $this->artisan('media:check')
            ->expectsOutputToContain("Media #{$unknown->id} is on unknown disk \"s3\"")
            ->expectsOutputToContain("Media #{$noId->id} is on Cloudinary but has no remote_id")
            ->assertExitCode(1);
    }

    public function test_a_listing_failure_is_reported(): void
    {
        $this->app->instance(CloudinaryClient::class, new class extends FakeCloudinaryClient
        {
            public function list(string $prefix, string $resourceType): iterable
            {
                throw new \RuntimeException('API rate limit reached');
            }
        });
        $this->app->forgetInstance(MediaStorageManager::class);
        config(['inspaya.media.disk' => 'cloudinary']);

        $this->artisan('media:check')
            ->expectsOutputToContain('Could not list the cloudinary disk: API rate limit reached')
            ->assertExitCode(1);
    }

    // media:cloudinary-probe -------------------------------------------------

    public function test_the_probe_reports_working_pdf_delivery_and_cleans_up(): void
    {
        config(['inspaya.media.cloudinary.url' => 'cloudinary://k:s@demo']);
        Http::fake(['res.cloudinary.com/*' => Http::response("%PDF-1.4\n...", 200)]);

        $this->artisan('media:cloudinary-probe')->expectsOutputToContain('PDF delivery works')->assertSuccessful();

        $this->assertSame([], $this->cloudinary->assets);
        $this->assertCount(1, $this->cloudinary->destroyed);
        $this->assertStringStartsWith('raw:'.CloudinaryProbe::PREFIX, $this->cloudinary->destroyed[0]);
    }

    public function test_the_probe_reports_blocked_pdf_delivery_and_cleans_up(): void
    {
        config(['inspaya.media.cloudinary.url' => 'cloudinary://k:s@demo']);
        Http::fake(['res.cloudinary.com/*' => Http::response('', 401)]);

        $this->artisan('media:cloudinary-probe')
            ->expectsOutputToContain('PDF delivery is blocked (HTTP 401)')
            ->assertExitCode(1);

        $this->assertSame([], $this->cloudinary->assets);
    }

    public function test_the_probe_needs_a_cloudinary_url(): void
    {
        Http::fake();

        $this->artisan('media:cloudinary-probe')->expectsOutputToContain('CLOUDINARY_URL is not set')->assertExitCode(1);

        Http::assertNothingSent();
        $this->assertSame([], $this->cloudinary->assets);
    }
}
