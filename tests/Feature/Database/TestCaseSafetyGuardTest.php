<?php

namespace Tests\Feature\Database;

use Illuminate\Config\Repository;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TestCaseSafetyGuardTest extends TestCase
{
    public function test_it_allows_testing_databases_and_sqlite(): void
    {
        $repo = new Repository([
            'database' => [
                'default' => 'sqlite',
                'connections' => [
                    'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
                ],
            ],
        ]);

        TestCase::guardAgainstNonTestingDatabase($repo);
        $this->assertTrue(true);
    }

    public function test_it_refuses_non_testing_databases_on_postgres_and_mysql(): void
    {
        $repo = new Repository([
            'database' => [
                'default' => 'pgsql',
                'connections' => [
                    'pgsql' => [
                        'driver' => 'pgsql',
                        'database' => 'inspaya_production',
                    ],
                ],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to run tests against [pgsql] database [inspaya_production]');
        TestCase::guardAgainstNonTestingDatabase($repo);
    }

    public function test_it_refuses_non_testing_database_urls(): void
    {
        $repo = new Repository([
            'database' => [
                'default' => 'pgsql',
                'connections' => [
                    'pgsql' => [
                        'driver' => 'pgsql',
                        'url' => 'postgres://user:pass@ep-xyz.neon.tech/inspaya_live',
                    ],
                ],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to run tests against [pgsql] database [inspaya_live]');
        TestCase::guardAgainstNonTestingDatabase($repo);
    }

    public function test_it_accepts_testing_database_urls(): void
    {
        $repo = new Repository([
            'database' => [
                'default' => 'pgsql',
                'connections' => [
                    'pgsql' => [
                        'driver' => 'pgsql',
                        'url' => 'postgres://user:pass@ep-xyz.neon.tech/inspaya_testing',
                    ],
                ],
            ],
        ]);

        TestCase::guardAgainstNonTestingDatabase($repo);
        $this->assertTrue(true);
    }

    // SQLite ------------------------------------------------------------------

    private static function sqlite(string $database, ?string $url = null): Repository
    {
        return new Repository(['database' => [
            'default' => 'sqlite',
            'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => $database, 'url' => $url]],
        ]]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowedSqlite(): array
    {
        return [
            'in memory' => [':memory:'],
            'relative, under tests/' => ['tests/database/app.sqlite'],
            'absolute, under tests/' => ['{base}/tests/app.sqlite'],
            'under storage/framework/testing/' => ['storage/framework/testing/app.sqlite'],
            'named _testing, anywhere' => ['/var/tmp/inspaya_testing.sqlite'],
            'named _testing, relative' => ['database/inspaya_testing.sqlite'],
            'dot segments that stay inside tests/' => ['tests/./a/../app.sqlite'],
        ];
    }

    #[DataProvider('allowedSqlite')]
    public function test_it_allows_sqlite_in_memory_under_the_test_directories_or_named_testing(string $database): void
    {
        TestCase::guardAgainstNonTestingDatabase(self::sqlite(str_replace('{base}', base_path(), $database)));
        $this->assertTrue(true);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedSqlite(): array
    {
        return [
            'the default development file' => ['{base}/database/database.sqlite'],
            'relative development file' => ['database/database.sqlite'],
            'empty' => [''],
            'climbing out of tests/' => ['tests/../database/database.sqlite'],
            'a directory that only starts with "tests"' => ['testsuite/app.sqlite'],
            'tests/ of another project' => ['/srv/other/tests/app.sqlite'],
            '_testing only in a directory name' => ['/srv/inspaya_testing/app.sqlite'],
            'climbing above the root' => ['/../../etc/app.sqlite'],
            'a file URI for memory' => ['file::memory:'],
        ];
    }

    #[DataProvider('refusedSqlite')]
    public function test_it_refuses_any_other_sqlite_file(string $database): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to run tests against [sqlite]');

        TestCase::guardAgainstNonTestingDatabase(self::sqlite(str_replace('{base}', base_path(), $database)));
    }

    public function test_a_symlink_under_tests_to_a_real_database_is_refused(): void
    {
        $base = sys_get_temp_dir().'/guard-'.bin2hex(random_bytes(6));
        mkdir($base.'/tests', 0777, true);
        mkdir($base.'/database');
        touch($base.'/database/database.sqlite');
        symlink($base.'/database/database.sqlite', $base.'/tests/app.sqlite');

        try {
            $this->expectException(RuntimeException::class);
            TestCase::guardAgainstNonTestingDatabase(self::sqlite('tests/app.sqlite'), $base);
        } finally {
            unlink($base.'/tests/app.sqlite');
            unlink($base.'/database/database.sqlite');
            rmdir($base.'/tests');
            rmdir($base.'/database');
            rmdir($base);
        }
    }

    public function test_a_sqlite_url_is_checked_by_the_path_the_connection_would_use(): void
    {
        // Laravel reads sqlite:///x as the relative path "x".
        TestCase::guardAgainstNonTestingDatabase(self::sqlite(':memory:', 'sqlite:///tests/app.sqlite'));
        TestCase::guardAgainstNonTestingDatabase(self::sqlite('database/database.sqlite', 'sqlite:///var/tmp/app_testing.sqlite'));

        $this->expectException(RuntimeException::class);
        TestCase::guardAgainstNonTestingDatabase(self::sqlite(':memory:', 'sqlite:///database/database.sqlite'));
    }
}
