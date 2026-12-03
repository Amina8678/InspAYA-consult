<?php

namespace Tests;

use App\Services\Media\Storage\CloudinaryClient;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\ParallelTesting;
use RuntimeException;
use Tests\Support\FakeCloudinaryClient;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuse to boot against anything but SQLite or a database whose name ends
     * in "_testing". RefreshDatabase wipes the target, so a mis-set DB_DATABASE
     * must never reach a development database such as `inspaya`.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        static::guardAgainstNonTestingDatabase($app['config']);

        // Storage::fake() wipes and reuses storage/framework/testing/disks/<disk>.
        // Suffix it with the database engine (or TEST_TOKEN when set) so
        // suites run side by side for different engines never share, and
        // so never delete, each other's fake files.
        ParallelTesting::resolveTokenUsing(
            fn () => $_SERVER['TEST_TOKEN'] ?? $app['config']->get('database.default'),
        );

        // Never reach Cloudinary from the suite; the opt-in live tests
        // (group cloudinary-live) build their own SDK client.
        $app->instance(CloudinaryClient::class, new FakeCloudinaryClient);

        return $app;
    }

    /**
     * SQLite is allowed only in memory, as a file inside the test
     * directories (tests/ or storage/framework/testing/), or as a file whose
     * name ends in "_testing" (e.g. inspaya_testing.sqlite). Every other
     * engine needs a database name ending in "_testing".
     *
     * @param  Repository  $configRepository
     */
    public static function guardAgainstNonTestingDatabase($configRepository, ?string $basePath = null): void
    {
        $connection = $configRepository->get('database.default');
        $config = $configRepository->get("database.connections.{$connection}", []);

        // Resolve a URL the same way the connection will.
        if (! empty($config['url'])) {
            $config = (new ConfigurationUrlParser)->parseConfiguration($config);
        }
        $database = (string) ($config['database'] ?? '');

        $allowed = ($config['driver'] ?? null) === 'sqlite'
            ? static::isTestingSqliteDatabase($database, $basePath ?? base_path())
            : str_ends_with($database, '_testing');

        if (! $allowed) {
            throw new RuntimeException(
                "Refusing to run tests against [{$connection}] database [{$database}]: "
                .'use SQLite in memory, a SQLite file under tests/ or storage/framework/testing/, '
                .'or a database whose name ends in "_testing".'
            );
        }
    }

    private static function isTestingSqliteDatabase(string $database, string $basePath): bool
    {
        if ($database === ':memory:') {
            return true;
        }

        if ($database === '' || str_contains($database, "\0")) {
            return false;
        }

        $path = static::normalisePath(str_starts_with($database, '/') ? $database : $basePath.'/'.$database);
        if ($path === null) {
            return false;
        }

        // Follow symlinks for files that exist, so a link under tests/ to a
        // real database elsewhere does not count as a test file.
        $real = realpath($path);
        if ($real !== false) {
            $path = $real;
        }

        if (str_ends_with(pathinfo($path, PATHINFO_FILENAME), '_testing')) {
            return true;
        }

        $base = realpath($basePath) ?: rtrim($basePath, '/');
        foreach (['tests', 'storage/framework/testing'] as $directory) {
            if (str_starts_with($path, $base.'/'.$directory.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves "." and ".." without touching the filesystem (the file may
     * not exist yet). Returns null if ".." would climb above the root.
     */
    private static function normalisePath(string $path): ?string
    {
        $parts = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);

                continue;
            }

            $parts[] = $segment;
        }

        return '/'.implode('/', $parts);
    }
}
