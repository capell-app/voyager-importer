<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\MariaDB;

use Capell\Core\Enums\Database\DatabaseCapability;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Support\InPlaceMariaDbSeries;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbFixture;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbTestCase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An in-place upgrade installs Layout Builder's sections into a database whose Capell tables carry a prefix. MariaDB rejects
 * identifiers over 64 characters (error 1059), so the sections indexes must use deterministic prefixed names.
 */
final class InPlaceMariaDbPrefixedSectionsSchemaTest extends InPlaceMariaDbTestCase
{
    public function test_content_sections_migrations_create_deterministic_prefixed_index_names_on_mariadb(): void
    {
        $admin = DB::connection();
        $version = data_get($admin->selectOne('SELECT VERSION() AS version'), 'version');
        $this->assertIsString($version);
        $this->assertNotNull(InPlaceMariaDbSeries::fromVersion($version));
        $this->assertSame(InPlaceMariaDbFixture::environment()->database, $admin->getDatabaseName());
        $this->assertSame('capell_sections', TableName::resolve('sections'));

        $migrations = dirname(__DIR__, 3) . '/layout-builder/database/migrations/';
        foreach (['2026_05_10_190844_01_create_sections_table.php', '2026_08_28_000003_change_section_visibility_to_datetime.php'] as $file) {
            $migration = require $migrations . $file;
            $this->assertInstanceOf(Migration::class, $migration);
            $this->assertTrue(method_exists($migration, 'up'));
            $migration->up();
        }

        // The visibility migration guards its index recreation, so a second run must not collide with the first.
        $repeat = require $migrations . '2026_08_28_000003_change_section_visibility_to_datetime.php';
        $this->assertTrue(is_object($repeat) && method_exists($repeat, 'up'));
        $repeat->up();

        $names = array_values(array_unique(array_map(
            static fn (object $row): string => is_string($name = data_get($row, 'name')) ? $name : '',
            $admin->select('SELECT INDEX_NAME AS name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$admin->getDatabaseName(), 'capell_sections']),
        )));
        $expected = [
            TableName::index('sections', ['site_id', 'blueprint_id', 'order'], 'index'),
            TableName::index('sections', ['site_id', 'blueprint_id', 'parent_id'], 'index'),
            TableName::index('sections', ['site_id', 'blueprint_id', 'visible_from', 'visible_until'], 'index'),
        ];
        // The JSON path index exists only where the dialect supports one; MariaDB 10.11 has no functional indexes.
        if (CapellDatabase::for($admin)->schemaDialect()->supports(DatabaseCapability::JsonPathIndex, $admin)) {
            $expected[] = TableName::namedIndex('sections', 'sections_page_id_index');
        } else {
            $this->assertNotContains(TableName::namedIndex('sections', 'sections_page_id_index'), $names);
        }

        foreach ($expected as $name) {
            $this->assertContains($name, $names);
        }

        // The four-column name is 69 characters unhashed, which is the identifier MariaDB refused with error 1059.
        $this->assertGreaterThan(64, strlen('capell_sections_site_id_blueprint_id_visible_from_visible_until_index'));
        $this->assertSame(63, strlen($expected[2]));
        foreach ($names as $name) {
            $this->assertLessThanOrEqual(64, strlen($name), $name);
        }
    }
}
