<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use RuntimeException;

/**
 * The disposable MariaDB server the in-place security suite runs against.
 *
 * Everything comes from CAPELL_TEST_INPLACE_MARIADB_* variables, which
 * scripts/voyager-inplace-mariadb.sh exports after provisioning. The suite is
 * skipped unless the credentials are present, and refuses any non-local host.
 */
final readonly class InPlaceMariaDbEnvironment
{
    public const string DEFAULT_DATABASE = 'capell_test_inplace_voyager_test';

    public const string DEFAULT_READER = 'voyager_inplace_reader';

    public const string DEFAULT_WRITER = 'voyager_inplace_writer';

    private const array LOCAL_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $otherDatabase,
        public string $adminUsername,
        public string $adminPassword,
        public string $readerUsername,
        public string $readerPassword,
        public string $writerUsername,
        public string $writerPassword,
    ) {}

    /** Null when the MariaDB credentials are absent, so the suite can skip. */
    public static function fromEnvironment(): ?self
    {
        $adminPassword = self::value('ADMIN_PASSWORD');
        $readerPassword = self::value('READER_PASSWORD');
        $writerPassword = self::value('WRITER_PASSWORD');
        if ($adminPassword === null || $readerPassword === null || $writerPassword === null) {
            return null;
        }

        $host = self::value('HOST') ?? '127.0.0.1';
        if (! in_array(strtolower($host), self::LOCAL_HOSTS, true)) {
            throw new RuntimeException('The in-place MariaDB suite changes grants and drops tables, so it only runs against a local host.');
        }

        $database = self::value('DATABASE') ?? self::DEFAULT_DATABASE;
        if (preg_match('/\Acapell_test_[a-z0-9_]+_test\z/D', $database) !== 1) {
            throw new RuntimeException('The in-place MariaDB database must be named capell_test_<name>_test.');
        }

        return new self(
            host: $host,
            port: (int) (self::value('PORT') ?? '3307'),
            database: $database,
            otherDatabase: preg_replace('/_test\z/D', '_other_test', $database) ?? $database . '_other',
            adminUsername: self::value('ADMIN_USERNAME') ?? 'root',
            adminPassword: $adminPassword,
            readerUsername: self::value('READER_USERNAME') ?? self::DEFAULT_READER,
            readerPassword: $readerPassword,
            writerUsername: self::value('WRITER_USERNAME') ?? self::DEFAULT_WRITER,
            writerPassword: $writerPassword,
        );
    }

    public static function skipReason(): string
    {
        return 'The in-place MariaDB suite needs a disposable MariaDB 10.11. Run `composer test:voyager-importer:mariadb`, or provision with scripts/voyager-inplace-mariadb.sh and export CAPELL_TEST_INPLACE_MARIADB_{ADMIN,READER,WRITER}_PASSWORD.';
    }

    public function account(string $username): string
    {
        return $username . '@%';
    }

    public function writerAccountLiteral(): string
    {
        return "'" . $this->writerUsername . "'@'%'";
    }

    private static function value(string $name): ?string
    {
        $value = getenv('CAPELL_TEST_INPLACE_MARIADB_' . $name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
