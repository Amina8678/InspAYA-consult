<?php

namespace App\Console\Commands;

use App\Services\Media\Storage\CloudinaryClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks, with the configured CLOUDINARY_URL, whether the account delivers
 * PDFs: uploads a one-page PDF as a raw asset (outside media/), fetches its
 * delivery URL, reports, and deletes it again. It writes to the Cloudinary
 * account, so it is run by hand, never by the app or the test suite.
 */
class CloudinaryProbe extends Command
{
    public const PREFIX = 'media-probe/';

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
        ."2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    protected $signature = 'media:cloudinary-probe';

    protected $description = 'Upload, fetch and delete a test PDF to see whether Cloudinary delivers PDFs (writes to the account)';

    public function handle(CloudinaryClient $client): int
    {
        if (blank(config('inspaya.media.cloudinary.url'))) {
            $this->components->error('CLOUDINARY_URL is not set.');

            return self::FAILURE;
        }

        $publicId = self::PREFIX.Str::uuid()->toString().'.pdf';
        $local = tempnam(sys_get_temp_dir(), 'probe');
        file_put_contents($local, self::PDF);

        try {
            $uploaded = $client->upload($local, $publicId, 'raw');
            $url = $client->url($uploaded['public_id'], 'raw', $uploaded['version']);
            $response = Http::timeout(20)->get($url);

            $delivered = $response->successful() && str_starts_with($response->body(), '%PDF');

            if ($delivered) {
                $this->components->info('PDF delivery works. You can set MEDIA_CLOUDINARY_PDFS=true.');
            } else {
                $this->components->error("PDF delivery is blocked (HTTP {$response->status()}). Keep MEDIA_CLOUDINARY_PDFS=false, "
                    .'or allow PDF and ZIP delivery in the Cloudinary console (Settings > Security) and run this again.');
            }

            return $delivered ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            $this->components->error('The probe failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            @unlink($local);
            try {
                $client->destroy($publicId, 'raw');
            } catch (Throwable $e) {
                $this->components->warn("Could not delete the test file {$publicId}: ".$e->getMessage());
            }
        }
    }
}
