<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\MariaDB;

use Capell\Core\Support\TableName;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbFixture;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbTestCase;
use Illuminate\Support\Facades\DB;

final class InPlaceMariaDbFixtureSchemaTest extends InPlaceMariaDbTestCase
{
    public function test_the_supported_harness_provisions_the_actual_prefixed_storage_and_external_tables(): void
    {
        $connection = DB::connection();
        self::assertSame(InPlaceMariaDbFixture::environment()->database, $connection->getDatabaseName());
        $schema = $connection->getSchemaBuilder();
        foreach (['import_sessions', 'import_source_keys', 'database_source_labels', 'database_source_label_locks', 'import_rollback_reports', 'import_rollback_audits'] as $table) {
            self::assertSame('capell_' . $table, TableName::resolve($table));
            self::assertTrue($schema->hasTable(TableName::resolve($table)), $table);
        }
        foreach (['settings', 'capell_settings', 'users', 'capell_roles', 'capell_permissions', 'capell_model_has_roles', 'capell_model_has_permissions', 'capell_role_has_permissions'] as $table) {
            self::assertTrue($schema->hasTable($table), $table);
        }
        self::assertTrue($schema->hasColumn('settings', 'value'));
        self::assertTrue($schema->hasColumn('capell_settings', 'payload'));
        self::assertSame(1, $connection->table('capell_database_source_label_locks')->count());
    }
}
