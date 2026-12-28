<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\MariaDB;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\VoyagerImporter\Actions\RunDedicatedVoyagerImportAction;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbFixture;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The same-database source contract for built-in entities: Voyager's unprefixed source tables and Capell's
 * prefixed destination tables share one MariaDB schema, the reader can only read, and the restricted writer
 * changes only the destination tables the previewed physical plan names.
 */
final class InPlaceMariaDbDedicatedImportTest extends InPlaceMariaDbTestCase
{
    /** Tables the import records its own session, mappings and rollback evidence in. */
    private const array BOOKKEEPING = ['import_sessions', 'import_source_keys', 'database_source_labels', 'import_rollback_reports', 'import_rollback_audits', 'site_domain_claim_locks'];

    public function test_a_dedicated_multi_entity_import_writes_only_its_planned_destination_tables_and_rolls_back_to_the_exact_prior_state(): void
    {
        // Voyager's own tables, unprefixed, in the same schema as Capell's prefixed tables.
        Schema::create('pages', static function (TableBlueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('status');
        });
        Schema::create('translations', static function (TableBlueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('table_name');
            $table->string('column_name');
            $table->unsignedInteger('foreign_key');
            $table->string('locale');
            $table->text('value');
            $table->timestamps();
        });
        ['admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $admin->table('pages')->insert([
            ['id' => 41, 'title' => 'About the plates', 'body' => '<p>Road legal plates.</p>', 'status' => 'ACTIVE'],
            ['id' => 42, 'title' => 'Delivery', 'body' => '<p>Next-day delivery.</p>', 'status' => 'INACTIVE'],
        ]);
        $admin->table('translations')->insert([
            ['id' => 1, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 41, 'locale' => 'fr_FR', 'value' => 'Les plaques', 'created_at' => null, 'updated_at' => null],
            ['id' => 2, 'table_name' => 'pages', 'column_name' => 'body', 'foreign_key' => 41, 'locale' => 'fr_FR', 'value' => '<p>Plaques légales.</p>', 'created_at' => null, 'updated_at' => null],
        ]);

        $site = Site::factory()->for(Language::factory()->default())->create();
        Language::factory()->create(['code' => 'fr']);
        Blueprint::factory()->page()->default()->create();
        Layout::factory()->create(['site_id' => $site->getKey(), 'default' => true]);
        $siteId = InPlaceMariaDbFixture::key($site);
        $environment = InPlaceMariaDbFixture::environment();
        $destinations = array_values(array_unique(array_map(static fn (string $class): string => (new $class)->getTable(), [Page::class, Translation::class, PageUrl::class, ContentGraphEdge::class])));
        foreach (['capell_site_domain_claim_locks', ...$destinations] as $table) {
            $admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $environment->database, $table, $environment->writerAccountLiteral()));
        }

        // A site session plans no settings, so the writer may not keep the fixture's settings grant: least privilege
        // is part of the contract, and the plan refuses any write privilege it does not name.
        $admin->statement(sprintf('REVOKE INSERT, UPDATE, DELETE ON `%s`.`capell_settings` FROM %s', $environment->database, $environment->writerAccountLiteral()));

        $bookkeeping = array_map(TableName::resolve(...), self::BOOKKEEPING);
        $sources = ['pages', 'translations', 'settings', 'users'];
        $sourceBefore = $this->rows($admin, $sources);
        $before = self::checksums($admin, $environment->database);
        $withBin = array_map(static fn (string $class): string => (new $class)->getTable(), [Page::class, Translation::class, PageUrl::class]);
        $outsideBin = static fn (): array => array_map(static fn (string $table): string => $admin->table($table)->whereNull('deleted_at')->orderBy('id')->get()->toJson(), $withBin);
        $liveBefore = $outsideBin();
        $options = VoyagerImportOptions::fromArray(['only' => ['pages', 'translations'], 'site_id' => $siteId, 'locale_map' => ['fr_FR' => 'fr']]);
        $actorId = InPlaceMariaDbFixture::key($actor);

        [$preview, $executed, $afterImport, $rerun, $rolledBack] = InPlaceMariaDbFixture::dedicatedProcess(static function () use ($options, $actorId, $actor, $environment): array {
            $action = resolve(RunDedicatedVoyagerImportAction::class);
            $preview = $action->handle('voyager-same-database', $actorId, $options, false, null, null);
            $executed = $action->handle('voyager-same-database', $actorId, $options, true, self::text(data_get($preview, 'write_plan_digest')), null);
            // The process holds only restricted profiles; the read-only one can still checksum every table.
            $afterImport = self::checksums(DB::connection('inplace_reader'), $environment->database);
            $again = $action->handle('voyager-same-database', $actorId, $options, false, null, null);
            $rerun = $action->handle('voyager-same-database', $actorId, $options, true, self::text(data_get($again, 'write_plan_digest')), null);
            $session = ImportSession::query()->where('uuid', self::text(data_get($executed, 'session')))->sole();
            // The saved source manifest and physical plan still match the database after the import and the rerun.
            DatabaseSourceManifest::fromArray($session->manifest ?? [])->assertUnchanged();

            // A dedicated-process report is rolled back from the same restricted profiles that wrote it.
            return [$preview, $executed, $afterImport, $rerun, ExecuteImportRollbackAction::run(ImportRollbackReport::query()->where('import_session_id', $session->getKey())->sole(), actor: $actor)];
        });

        // The preview counts every source table it reads and plans writes only to prefixed Capell tables.
        // Voyager and the host share the users and settings tables in one database; both are read as source only.
        $this->assertSame(['users' => 1, 'settings' => 1, 'pages' => 2, 'translations' => 2], data_get($preview, 'planned'));
        $planned = array_values(array_unique(array_map(self::text(...), array_values((array) data_get($preview, 'write_plan.targets')))));
        $this->assertSame([], array_intersect($planned, $sources), 'A destination table must never be a Voyager source table.');

        // The import created both pages and the French translation once; the rerun changed nothing.
        $this->assertSame(2, data_get($executed, 'entities.pages.created'));
        $this->assertSame(2, data_get($executed, 'entities.translations.created'));
        $this->assertSame(2, data_get($rerun, 'entities.pages.skipped'));
        $this->assertSame(2, data_get($rerun, 'entities.translations.skipped'));
        $this->assertSame(0, data_get($rerun, 'entities.pages.created'));

        // Disjoint writes: every changed table is a planned destination or the import's own bookkeeping.
        $changed = array_keys(array_diff_assoc($afterImport, $before));
        $this->assertNotSame([], $changed);
        $this->assertSame([], array_values(array_diff($changed, $planned, $bookkeeping)), 'Only planned destination and bookkeeping tables may change.');
        $this->assertSame([], array_values(array_intersect($changed, $sources)));
        $this->assertSame($sourceBefore, $this->rows($admin, $sources));

        // Undoing leaves every destination table as it was, apart from the pages that wait in the bin with their words.
        $this->assertSame([], $rolledBack->skipped);
        $this->assertGreaterThanOrEqual(2, $rolledBack->deleted);
        $final = self::checksums($admin, $environment->database);
        $this->assertSame([], array_values(array_diff(array_keys(array_diff_assoc($final, $before)), $bookkeeping, $withBin)));
        $this->assertEquals($liveBefore, $outsideBin());
        $this->assertSame($sourceBefore, $this->rows($admin, $sources));
        $this->assertSame(2, Page::query()->withoutGlobalScopes()->onlyTrashed()->whereIn('name', ['About the plates', 'Delivery'])->count());
        $this->assertSame(2, Page::query()->withoutGlobalScopes()->whereIn('name', ['About the plates', 'Delivery'])->count());
    }

    /**
     * Content checksums of every base table, so any write outside the plan shows up by name.
     *
     * @return array<string, string>
     */
    private static function checksums(Connection $admin, string $database): array
    {
        $checksums = [];
        foreach ($admin->select('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME', [$database, 'BASE TABLE']) as $row) {
            $name = self::text(data_get($row, 'name'));
            $result = $admin->selectOne(sprintf('CHECKSUM TABLE `%s` EXTENDED', str_replace('`', '``', $name)));
            $checksums[$name] = self::text(data_get($result, 'Checksum'));
        }

        return $checksums;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, string>
     */
    private function rows(Connection $admin, array $tables): array
    {
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = $admin->table($table)->orderBy('id')->get()->toJson();
        }

        return $rows;
    }
}
