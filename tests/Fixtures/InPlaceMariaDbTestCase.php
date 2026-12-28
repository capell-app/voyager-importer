<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Capell\VoyagerImporter\Tests\VoyagerImporterTestCase;
use Illuminate\Support\Facades\DB;
use Override;
use RuntimeException;

abstract class InPlaceMariaDbTestCase extends VoyagerImporterTestCase
{
    private static ?InPlaceMariaDbCopy $copy = null;

    private static int $timesMigrated = 0;

    /** @var array<string, string|false> */
    private array $previousEnvironment = [];

    #[Override]
    protected function setUp(): void
    {
        $environment = InPlaceMariaDbEnvironment::fromEnvironment();
        if (! $environment instanceof InPlaceMariaDbEnvironment) {
            self::markTestSkipped(InPlaceMariaDbEnvironment::skipReason());
        }

        // The shared harness decides from the process environment whether the database is server-backed and must be built
        // afresh for every test (see migrateDatabases()), and its test-database guard reads the same variables, so they are set for the test's duration.
        foreach ([
            'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_SOCKET' => '', 'DB_HOST' => $environment->host, 'DB_PORT' => (string) $environment->port,
            'DB_DATABASE' => $environment->database, 'DB_USERNAME' => $environment->adminUsername, 'DB_PASSWORD' => $environment->adminPassword,
        ] as $name => $value) {
            $this->previousEnvironment[$name] = getenv($name);
            putenv($name . '=' . $value);
        }

        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        if ($this->previousEnvironment === []) {
            // Skipped before the application was built, so there is nothing to tear down.
            return;
        }

        try {
            parent::tearDown();
        } finally {
            foreach ($this->previousEnvironment as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }

            $this->previousEnvironment = [];
        }
    }

    protected static function migratedCopy(): InPlaceMariaDbCopy
    {
        return self::$copy ?? throw new RuntimeException('The in-place MariaDB suite has not migrated its database yet.');
    }

    protected static function timesMigrated(): int
    {
        return self::$timesMigrated;
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);
        config([
            'capell.database.table_prefix' => 'capell_',
            'settings.repositories.database.model' => InPlaceSettingsProperty::class,
            'settings.repositories.database.table' => 'capell_settings',
            'migration-assistant.rollback_targets.setting' => InPlaceSettingsProperty::class,
        ]);
        foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
            config(['permission.table_names.' . $table => 'capell_' . $table]);
        }
    }

    /** @return list<string> */
    #[Override]
    protected function connectionsToTransact(): array
    {
        // Real distinct principals must see committed fixture rows; imports own their transactions.
        return [];
    }

    /** @return list<string> */
    #[Override]
    protected function dependencyMigrationSourceFiles(): array
    {
        return [...parent::dependencyMigrationSourceFiles(), __DIR__ . '/Database/migrations/2026_11_07_000001_prepare_in_place_voyager_fixture.php'];
    }

    /** The first test of a run migrates, and every later one gets a copy of that database: the migrations take minutes. */
    #[Override]
    protected function migrateDatabases(): void
    {
        if (self::$copy instanceof InPlaceMariaDbCopy) {
            self::$copy->load(DB::connection());

            return;
        }

        parent::migrateDatabases();
        self::$timesMigrated++;
        self::$copy = InPlaceMariaDbCopy::take(DB::connection());
    }
}
