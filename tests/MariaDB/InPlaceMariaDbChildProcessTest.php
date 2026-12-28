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
use Capell\MigrationAssistant\Actions\BuildDedicatedImportConfigurationAction;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\RollbackProvenance;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbEnvironment;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbFixture;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Override;
use Symfony\Component\Process\Process;

/**
 * The dedicated import as an operator runs it: the ordinary application launches a child Laravel process that boots
 * from a private configuration cache holding only the restricted profiles, with the writer as its default before any
 * provider runs. Preview, execute, an unchanged rerun and the rollback each run in their own child.
 */
final class InPlaceMariaDbChildProcessTest extends InPlaceMariaDbTestCase
{
    private const array BOOKKEEPING = ['import_sessions', 'import_source_keys', 'database_source_labels', 'import_rollback_reports', 'import_rollback_audits', 'site_domain_claim_locks'];

    private const array SOURCES = ['pages', 'translations', 'settings', 'users'];

    private Connection $admin;

    private InPlaceMariaDbEnvironment $environment;

    private int $siteId;

    private int $actorId;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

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
        ['admin' => $this->admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $this->admin->table('pages')->insert([
            ['id' => 41, 'title' => 'About the plates', 'body' => '<p>Road legal plates.</p>', 'status' => 'ACTIVE'],
            ['id' => 42, 'title' => 'Delivery', 'body' => '<p>Next-day delivery.</p>', 'status' => 'INACTIVE'],
        ]);
        $this->admin->table('translations')->insert([
            ['id' => 1, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 41, 'locale' => 'fr_FR', 'value' => 'Les plaques', 'created_at' => null, 'updated_at' => null],
        ]);

        $site = Site::factory()->for(Language::factory()->default())->create();
        Language::factory()->create(['code' => 'fr']);
        Blueprint::factory()->page()->default()->create();
        Layout::factory()->create(['site_id' => $site->getKey(), 'default' => true]);
        $this->siteId = InPlaceMariaDbFixture::key($site);
        $this->actorId = InPlaceMariaDbFixture::key($actor);
        $this->environment = InPlaceMariaDbFixture::environment();
        foreach (array_unique(['capell_site_domain_claim_locks', ...array_map(static fn (string $class): string => (new $class)->getTable(), [Page::class, Translation::class, PageUrl::class, ContentGraphEdge::class])]) as $table) {
            $this->admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $this->environment->database, $table, $this->environment->writerAccountLiteral()));
        }

        $this->admin->statement(sprintf('REVOKE INSERT, UPDATE, DELETE ON `%s`.`capell_settings` FROM %s', $this->environment->database, $this->environment->writerAccountLiteral()));

        // The parent is the ordinary application: its default stays the administrative connection, and it names the
        // three restricted profiles the launcher may hand to a child.
        config([
            'database.connections.inplace_inspector' => [...(array) config('database.connections.inplace_admin'), 'username' => $this->environment->inspectorUsername, 'password' => $this->environment->inspectorPassword],
            'voyager-importer.in_place.inspector_connection' => 'inplace_inspector',
            'migration-assistant.dedicated_process.entry' => dirname(__DIR__) . '/Fixtures/dedicated-artisan.php',
            'voyager-importer-testing.child' => ['base_path' => base_path(), 'providers' => array_keys(app()->getLoadedProviders())],
        ]);
    }

    public function test_an_operator_launched_child_previews_imports_reruns_and_rolls_back_through_only_the_restricted_profiles(): void
    {
        $sourceBefore = $this->rows(self::SOURCES);
        $before = $this->checksums();
        $liveBefore = $this->liveRows();
        $bookkeeping = array_map(TableName::resolve(...), self::BOOKKEEPING);
        $options = ['--in-place' => true, '--dedicated' => true, '--only' => 'pages,translations', '--site-id' => (string) $this->siteId, '--locale-map' => 'fr_FR=fr', '--source-label' => 'voyager-same-database', '--actor-id' => (string) $this->actorId, '--json' => true];

        [$exit, $preview] = $this->launch('voyager-importer:import', $options);
        $this->assertSame(0, $exit, json_encode($preview, JSON_THROW_ON_ERROR));
        $this->assertSame($before, $this->checksums(), 'A preview child writes nothing.');
        $this->assertSame(['users' => 1, 'settings' => 1, 'pages' => 2, 'translations' => 1], data_get($preview, 'planned'));

        [$exit, $executed] = $this->launch('voyager-importer:import', [...$options, '--execute' => true, '--force' => true, '--write-plan-digest' => self::text(data_get($preview, 'write_plan_digest'))]);
        $this->assertSame(0, $exit, json_encode($executed, JSON_THROW_ON_ERROR));
        $this->assertSame(2, data_get($executed, 'entities.pages.created'));
        $this->assertSame(1, data_get($executed, 'entities.translations.created'));
        $afterImport = $this->checksums();

        // Disjoint writes from the child: only planned destinations and the import's own evidence changed.
        $planned = array_values(array_unique(array_map(self::text(...), array_values((array) data_get($preview, 'write_plan.targets')))));
        $changed = array_keys(array_diff_assoc($afterImport, $before));
        $this->assertNotSame([], $changed);
        $this->assertSame([], array_values(array_diff($changed, $planned, $bookkeeping)));
        $this->assertSame($sourceBefore, $this->rows(self::SOURCES));

        [, $again] = $this->launch('voyager-importer:import', $options);
        [$exit, $rerun] = $this->launch('voyager-importer:import', [...$options, '--execute' => true, '--force' => true, '--write-plan-digest' => self::text(data_get($again, 'write_plan_digest'))]);
        $this->assertSame(0, $exit);
        $this->assertSame(2, data_get($rerun, 'entities.pages.skipped'));
        $this->assertSame(0, data_get($rerun, 'entities.pages.created'));

        // The ordinary application cannot roll a dedicated import back itself: it is refused and changes nothing.
        // A refusal may record its own audit evidence, so only the destination and source tables are compared.
        $beforeRefusal = array_diff_key($this->checksums(), array_flip($bookkeeping));
        try {
            $refusedExit = Artisan::call('migration-assistant:rollback-execute', ['session' => self::text(data_get($executed, 'session')), '--actor' => (string) $this->actorId, '--json' => true, '--force' => true]);
        } catch (ImportRefusedException) {
            $refusedExit = 1;
        }

        $this->assertNotSame(0, $refusedExit);
        $this->assertSame($beforeRefusal, array_diff_key($this->checksums(), array_flip($bookkeeping)));

        // The rollback of a dedicated import runs in its own child, limited to the profiles the import recorded.
        [$exit, $rolledBack] = $this->launch('migration-assistant:rollback-execute', ['session' => self::text(data_get($executed, 'session')), '--dedicated' => true, '--actor' => (string) $this->actorId, '--json' => true, '--force' => true]);
        $this->assertSame(0, $exit, json_encode($rolledBack, JSON_THROW_ON_ERROR));
        $this->assertSame([], data_get($rolledBack, 'skipped'));
        $this->assertEquals($liveBefore, $this->liveRows(), 'Outside the bin everything is as it was before the import.');
        $this->assertSame($sourceBefore, $this->rows(self::SOURCES));

        // The pages wait in the bin, and do not stop the same import from running again.
        $binned = Page::query()->withoutGlobalScopes()->onlyTrashed()->where('site_id', $this->siteId)->get();
        $this->assertCount(2, $binned);
        [, $afresh] = $this->launch('voyager-importer:import', $options);
        [$exit, $repeated] = $this->launch('voyager-importer:import', [...$options, '--execute' => true, '--force' => true, '--write-plan-digest' => self::text(data_get($afresh, 'write_plan_digest'))]);
        $this->assertSame(0, $exit, json_encode($repeated, JSON_THROW_ON_ERROR));
        $this->assertSame(2, data_get($repeated, 'entities.pages.created'));
        $this->assertSame(2, Page::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereIn('name', $binned->pluck('name'))->count());

        // No child left its private configuration cache, which held the restricted credentials, behind.
        $this->assertSame([], File::glob(storage_path('framework/dedicated-imports/*')));
    }

    public function test_a_writer_set_up_by_the_earlier_guide_is_told_which_right_is_missing_before_any_write(): void
    {
        // The earlier guide did not name the table in which Core keeps the order of page changes.
        $this->admin->statement(sprintf('REVOKE INSERT, UPDATE, DELETE ON `%s`.`capell_site_domain_claim_locks` FROM %s', $this->environment->database, $this->environment->writerAccountLiteral()));
        $before = $this->checksums();
        $options = ['--in-place' => true, '--dedicated' => true, '--only' => 'pages,translations', '--site-id' => (string) $this->siteId, '--locale-map' => 'fr_FR=fr', '--source-label' => 'voyager-same-database', '--actor-id' => (string) $this->actorId, '--json' => true];

        foreach ([[], ['--execute' => true, '--force' => true, '--write-plan-digest' => str_repeat('a', 64)]] as $mode) {
            [$exit, $refused] = $this->launch('voyager-importer:import', [...$options, ...$mode]);
            $this->assertSame(1, $exit, json_encode($refused, JSON_THROW_ON_ERROR));
            $this->assertSame('privilege_outside_plan', data_get($refused, 'reason'), json_encode($refused, JSON_THROW_ON_ERROR));
            $this->assertStringContainsString('lacks these rights: INSERT, UPDATE, DELETE on capell_site_domain_claim_locks.', self::text(data_get($refused, 'cause')));
        }

        $this->assertSame($before, $this->checksums());
    }

    public function test_every_missing_right_is_named_for_both_accounts_before_any_write(): void
    {
        $options = ['--in-place' => true, '--dedicated' => true, '--only' => 'pages,translations', '--site-id' => (string) $this->siteId, '--locale-map' => 'fr_FR=fr', '--source-label' => 'voyager-same-database', '--actor-id' => (string) $this->actorId, '--json' => true];
        $before = $this->checksums();
        $reader = sprintf("'%s'@'%%'", $this->environment->readerUsername);
        $this->admin->statement(sprintf('REVOKE SELECT ON `%s`.`capell_site_domain_claim_locks` FROM %s', $this->environment->database, $reader));

        [$exit, $refused] = $this->launch('voyager-importer:import', $options);
        $this->assertSame(1, $exit);
        $this->assertSame('metadata_visibility', data_get($refused, 'reason'), json_encode($refused, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('lacks this right: SELECT on capell_site_domain_claim_locks. Grant it and try again.', self::text(data_get($refused, 'cause')));

        $tables = ['capell_site_domain_claim_locks', 'capell_import_sessions', 'capell_import_source_keys', 'capell_database_source_labels', 'capell_import_rollback_reports', 'capell_import_rollback_audits', ...array_map(static fn (string $class): string => (new $class)->getTable(), [Page::class, Translation::class, PageUrl::class, ContentGraphEdge::class])];
        foreach ($tables as $table) {
            $this->admin->statement(sprintf('REVOKE INSERT, UPDATE, DELETE ON `%s`.`%s` FROM %s', $this->environment->database, $table, $this->environment->writerAccountLiteral()));
        }

        [$exit, $refused] = $this->launch('voyager-importer:import', $options);
        $cause = self::text(data_get($refused, 'cause'));
        $this->assertSame(1, $exit);
        $this->assertSame('privilege_outside_plan', data_get($refused, 'reason'), json_encode($refused, JSON_THROW_ON_ERROR));
        foreach ($tables as $table) {
            $this->assertStringContainsString($table, $cause);
        }

        $this->assertStringEndsWith('Grant them and try again.', $cause);
        $this->assertSame($before, $this->checksums());
    }

    public function test_an_import_made_before_the_update_is_undone_once_its_account_has_the_new_right(): void
    {
        $liveBefore = $this->liveRows();
        $options = ['--in-place' => true, '--dedicated' => true, '--only' => 'pages,translations', '--site-id' => (string) $this->siteId, '--locale-map' => 'fr_FR=fr', '--source-label' => 'voyager-same-database', '--actor-id' => (string) $this->actorId, '--json' => true];
        [, $preview] = $this->launch('voyager-importer:import', $options);
        [$exit, $executed] = $this->launch('voyager-importer:import', [...$options, '--execute' => true, '--force' => true, '--write-plan-digest' => self::text(data_get($preview, 'write_plan_digest'))]);
        $this->assertSame(0, $exit, json_encode($executed, JSON_THROW_ON_ERROR));

        // What the earlier version recorded: no table for the order of page changes, and a proof of the rights of that day.
        $session = ImportSession::query()->where('uuid', self::text(data_get($executed, 'session')))->sole();
        $report = ImportRollbackReport::query()->where('import_session_id', $session->getKey())->sole();
        $manifest = (array) $session->manifest;
        $plan = self::section($manifest, 'write_plan');
        $storage = self::section($plan, 'storage');
        $this->assertArrayHasKey('site_domain_claim_locks', $storage);
        unset($storage['site_domain_claim_locks'], $plan['settled_digest']);
        $plan = [...$plan, 'storage' => $storage, 'proof_digest' => hash('sha256', 'the rights of that day')];
        $session->forceFill(['manifest' => [...$manifest, 'write_plan' => $plan]])->saveQuietly();
        $provenance = [...(array) $report->provenance, 'write_plan' => $plan];
        $report->forceFill(['provenance' => $provenance, 'provenance_signature' => RollbackProvenance::sign($provenance)])->saveQuietly();

        $right = sprintf('INSERT, UPDATE, DELETE ON `%s`.`capell_site_domain_claim_locks`', $this->environment->database);
        $undo = ['session' => (string) $session->uuid, '--dedicated' => true, '--force' => true, '--actor' => (string) $this->actorId, '--json' => true];
        $this->admin->statement('REVOKE ' . $right . ' FROM ' . $this->environment->writerAccountLiteral());
        $imported = $this->checksums();
        [$exit, $refused] = $this->launch('migration-assistant:rollback-execute', $undo);
        $this->assertNotSame(0, $exit);
        $this->assertSame('privilege_outside_plan', data_get($refused, 'reason'), json_encode($refused, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('lacks these rights: INSERT, UPDATE, DELETE on capell_site_domain_claim_locks. Grant them and try again.', self::text(data_get($refused, 'cause')));
        $this->assertSame($imported, $this->checksums(), 'A refused undo removes nothing.');

        $this->admin->statement('GRANT ' . $right . ' TO ' . $this->environment->writerAccountLiteral());
        [$exit, $undone] = $this->launch('migration-assistant:rollback-execute', $undo);
        $this->assertSame(0, $exit, json_encode($undone, JSON_THROW_ON_ERROR));
        $this->assertSame([], data_get($undone, 'skipped'));
        $this->assertEquals($liveBefore, $this->liveRows());
        $this->assertCount(2, Page::query()->withoutGlobalScopes()->onlyTrashed()->where('site_id', $this->siteId)->get());
    }

    public function test_an_undo_puts_every_imported_page_in_the_bin_after_the_site_got_another_page_and_an_update(): void
    {
        $older = Page::factory()->create(['site_id' => $this->siteId]);
        $liveBefore = $this->liveRows();
        $session = $this->importPages();
        $imported = $this->importedPages();
        $this->assertCount(4, $imported);

        // Both change the row of every imported page, and nobody edited one.
        $added = Page::factory()->parent($older)->create(['site_id' => $this->siteId]);
        $this->assertNotSame(array_column($imported, '_lft', 'id'), array_column($this->importedPages(), '_lft', 'id'));
        Schema::table((new Page)->getTable(), static fn (TableBlueprint $table) => $table->string('added_later')->default('new'));

        [$exit, $undone] = $this->launch('migration-assistant:rollback-execute', ['session' => $session, '--dedicated' => true, '--actor' => (string) $this->actorId, '--json' => true, '--force' => true]);

        $this->assertSame(0, $exit, json_encode($undone, JSON_THROW_ON_ERROR));
        $this->assertSame([], data_get($undone, 'skipped'));
        $this->assertSame([], $this->importedPages(binned: false));
        $this->assertCount(4, $this->importedPages());
        $added->forceDelete();
        $belongings = array_flip(array_map(static fn (string $class): string => (new $class)->getTable(), [Translation::class, PageUrl::class, ContentGraphEdge::class]));
        $this->assertEquals(array_intersect_key($liveBefore, $belongings), array_intersect_key($this->liveRows(), $belongings));
    }

    public function test_an_undo_leaves_an_edited_page_whole_and_puts_the_others_in_the_bin(): void
    {
        $session = $this->importPages();
        $words = $this->rows([(new Translation)->getTable(), (new PageUrl)->getTable()]);
        $edited = Page::query()->withoutGlobalScopes()->where('name', 'About the plates')->sole();
        $edited->forceFill(['name' => 'Edited by hand'])->save();
        $belongsToEdited = static fn (array $rows, string $owner): array => array_values(array_filter($rows, static fn (mixed $row): bool => in_array(data_get($row, $owner . '_id'), [$edited->id, (string) $edited->id], true) && in_array(data_get($row, $owner . '_type'), [$edited->getMorphClass(), Page::class], true)));
        $wordsBefore = $belongsToEdited($words[(new Translation)->getTable()], 'translatable');
        $addressesBefore = $belongsToEdited($words[(new PageUrl)->getTable()], 'pageable');
        $this->assertNotSame([], $wordsBefore);

        [$exit, $undone] = $this->launch('migration-assistant:rollback-execute', ['session' => $session, '--dedicated' => true, '--actor' => (string) $this->actorId, '--json' => true, '--force' => true]);

        $this->assertSame(0, $exit, json_encode($undone, JSON_THROW_ON_ERROR));
        $this->assertSame([$edited->id], array_column($this->importedPages(binned: false), 'id'));
        $this->assertCount(4, $this->importedPages());
        $left = $this->rows([(new Translation)->getTable(), (new PageUrl)->getTable()]);
        $this->assertEquals($wordsBefore, $belongsToEdited($left[(new Translation)->getTable()], 'translatable'));
        $this->assertEquals($addressesBefore, $belongsToEdited($left[(new PageUrl)->getTable()], 'pageable'));
        $this->assertContains('edited_after_import', array_column((array) data_get($undone, 'skipped'), 'reason'));
        $this->assertContains('owner_kept', array_column((array) data_get($undone, 'skipped'), 'reason'));
    }

    public function test_an_undo_leaves_a_page_whole_when_only_its_words_changed(): void
    {
        $session = $this->importPages();
        $page = Page::query()->withoutGlobalScopes()->where('name', 'About the plates')->sole();
        [$words, $addresses] = [(new Translation)->getTable(), (new PageUrl)->getTable()];
        $belongings = fn (): array => [
            $this->admin->table($words)->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->orderBy('id')->get()->all(),
            $this->admin->table($addresses)->where('pageable_type', $page->getMorphClass())->where('pageable_id', $page->id)->orderBy('id')->get()->all(),
        ];
        $this->admin->table($words)->where('translatable_id', $page->id)->where('title', 'Les plaques')->update(['title' => 'Par une personne']);
        $before = $belongings();
        $this->assertCount(2, $before[0]);

        [$exit, $undone] = $this->launch('migration-assistant:rollback-execute', ['session' => $session, '--dedicated' => true, '--actor' => (string) $this->actorId, '--json' => true, '--force' => true]);

        $this->assertSame(0, $exit, json_encode($undone, JSON_THROW_ON_ERROR));
        $this->assertSame([$page->id], array_column($this->importedPages(binned: false), 'id'));
        $this->assertEquals($before, $belongings());
        $this->assertContains('part_kept', array_column((array) data_get($undone, 'skipped'), 'reason'));
    }

    public function test_an_undo_puts_a_page_in_the_bin_with_its_words_when_a_page_beneath_it_is_in_the_bin(): void
    {
        $session = $this->importPages();
        $page = Page::query()->withoutGlobalScopes()->where('name', 'About the plates')->sole();
        $beneath = Page::factory()->parent($page)->create(['site_id' => $this->siteId]);
        $beneath->delete();
        $live = fn (string $table, string $owner): int => $this->admin->table($table)->where($owner . '_type', $page->getMorphClass())->where($owner . '_id', $page->id)->whereNull('deleted_at')->count();
        $counts = [$live((new Translation)->getTable(), 'translatable'), $live((new PageUrl)->getTable(), 'pageable')];
        $this->assertSame(2, $counts[0]);

        [$exit, $undone] = $this->launch('migration-assistant:rollback-execute', ['session' => $session, '--dedicated' => true, '--actor' => (string) $this->actorId, '--json' => true, '--force' => true]);

        $this->assertSame(0, $exit, json_encode($undone, JSON_THROW_ON_ERROR));
        $this->assertSame([], data_get($undone, 'skipped'));
        $this->assertSame([], $this->importedPages(binned: false));
        $this->assertCount(4, $this->importedPages());
        $this->assertTrue(Page::query()->withoutGlobalScopes()->onlyTrashed()->whereKey($page->id)->exists());
        $this->assertTrue(Page::query()->withoutGlobalScopes()->onlyTrashed()->whereKey($beneath->id)->exists());
        $this->assertSame([0, 0], [$live((new Translation)->getTable(), 'translatable'), $live((new PageUrl)->getTable(), 'pageable')]);

        Page::query()->withoutGlobalScopes()->onlyTrashed()->findOrFail($page->id)->restore();
        $this->assertSame($counts, [$live((new Translation)->getTable(), 'translatable'), $live((new PageUrl)->getTable(), 'pageable')]);
    }

    public function test_an_undo_leaves_and_names_the_pages_it_cannot_check(): void
    {
        foreach ([$this->environment->writerAccountLiteral(), "'" . $this->environment->readerUsername . "'@'%'"] as $account) {
            $this->admin->statement(sprintf('REVOKE SELECT ON `%s`.`%s` FROM %s', $this->environment->database, TableName::resolve('asset_attachments'), $account));
        }

        $session = $this->importPages();

        [$exit, $undone] = $this->launch('migration-assistant:rollback-execute', ['session' => $session, '--dedicated' => true, '--actor' => (string) $this->actorId, '--json' => true, '--force' => true]);

        $this->assertSame(0, $exit, json_encode($undone, JSON_THROW_ON_ERROR));
        $this->assertCount(4, $this->importedPages());
        $this->assertContains('cannot_tell', array_column((array) data_get($undone, 'skipped'), 'reason'));
    }

    public function test_a_child_whose_default_is_not_the_writer_is_refused_before_any_write(): void
    {
        $configuration = $this->childConfiguration();
        $configuration['database'] = [...self::section($configuration, 'database'), 'default' => 'inplace_reader'];

        $this->assertRefusedWithoutWrites($configuration, []);
    }

    public function test_a_child_given_an_ambient_administrative_credential_is_refused_before_any_write(): void
    {
        $this->assertRefusedWithoutWrites($this->childConfiguration(), ['DB_PASSWORD' => $this->environment->adminPassword]);
    }

    public function test_a_child_booted_from_a_cache_holding_the_administrative_connection_is_refused_before_any_write(): void
    {
        $configuration = $this->childConfiguration();
        $database = self::section($configuration, 'database');
        $configuration['database'] = [...$database, 'connections' => [...self::section($database, 'connections'), 'inplace_admin' => config('database.connections.inplace_admin')]];

        $this->assertRefusedWithoutWrites($configuration, []);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    /**
     * @param  array<array-key, mixed>  $configuration
     * @return array<array-key, mixed>
     */
    private static function section(array $configuration, string $key): array
    {
        $section = $configuration[$key] ?? [];

        return is_array($section) ? $section : [];
    }

    /** Imports four pages through the commands an operator runs, and gives the session. */
    private function importPages(): string
    {
        $this->admin->table('pages')->insert([
            ['id' => 43, 'title' => 'Fitting', 'body' => '<p>How to fit a plate.</p>', 'status' => 'ACTIVE'],
            ['id' => 44, 'title' => 'Returns', 'body' => '<p>Thirty days.</p>', 'status' => 'ACTIVE'],
        ]);
        $options = ['--in-place' => true, '--dedicated' => true, '--only' => 'pages,translations', '--site-id' => (string) $this->siteId, '--locale-map' => 'fr_FR=fr', '--source-label' => 'voyager-same-database', '--actor-id' => (string) $this->actorId, '--json' => true];
        [, $preview] = $this->launch('voyager-importer:import', $options);
        [$exit, $executed] = $this->launch('voyager-importer:import', [...$options, '--execute' => true, '--force' => true, '--write-plan-digest' => self::text(data_get($preview, 'write_plan_digest'))]);
        $this->assertSame(0, $exit, json_encode($executed, JSON_THROW_ON_ERROR));

        return self::text(data_get($executed, 'session'));
    }

    /** @return list<array<string, mixed>> by id */
    private function importedPages(bool $binned = true): array
    {
        return array_values(array_map(static fn (object $row): array => (array) $row, $this->admin->table((new Page)->getTable())->whereIn('name', ['About the plates', 'Edited by hand', 'Delivery', 'Fitting', 'Returns'])->when(! $binned, static fn ($pages) => $pages->whereNull('deleted_at'))->orderBy('id')->get()->all()));
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @param  array<string, string>  $ambient
     */
    private function assertRefusedWithoutWrites(array $configuration, array $ambient): void
    {
        $before = $this->checksums();
        $directory = storage_path('framework/dedicated-imports/refusal-' . bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory, 0700);
        $path = $directory . '/config.php';
        File::put($path, '<?php return ' . var_export($configuration, true) . ';');
        try {
            $environment = [...array_fill_keys(array_keys([...getenv(), ...$_ENV]), false), ...$ambient, 'APP_CONFIG_CACHE' => $path];
            $process = new Process([PHP_BINARY, self::text(config('migration-assistant.dedicated_process.entry')), 'voyager-importer:import', '--in-place', '--in-place-process', '--only=pages,translations', '--site-id=' . $this->siteId, '--locale-map=fr_FR=fr', '--source-label=voyager-same-database', '--json'], base_path(), $environment, null, null);
            $process->run();
        } finally {
            File::deleteDirectory($directory);
        }

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('profile_database_mismatch', data_get(json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR), 'reason'), $process->getOutput());
        $this->assertSame($before, $this->checksums());
    }

    /** @return array<string, mixed> */
    private function childConfiguration(): array
    {
        /** @var array<string, mixed> $current */
        $current = config()->all();

        return resolve(BuildDedicatedImportConfigurationAction::class)->handle($current, 'inplace_inspector', 'inplace_reader', 'inplace_writer');
    }

    /**
     * @param  array<string, bool|string>  $parameters
     * @return array{int, array<string, mixed>}
     */
    private function launch(string $command, array $parameters): array
    {
        $exit = Artisan::call($command, $parameters);
        $output = trim(Artisan::output());
        $start = strpos($output, '{');
        $decoded = $start === false ? null : json_decode(substr($output, $start), true);

        return [$exit, is_array($decoded) ? $decoded : ['raw' => $output]];
    }

    /** @return array<string, string> */
    private function checksums(): array
    {
        $checksums = [];
        foreach ($this->admin->select('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME', [$this->environment->database, 'BASE TABLE']) as $row) {
            $name = self::text(data_get($row, 'name'));
            $checksums[$name] = self::text(data_get($this->admin->selectOne(sprintf('CHECKSUM TABLE `%s` EXTENDED', str_replace('`', '``', $name))), 'Checksum'));
        }

        return $checksums;
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(array $tables): array
    {
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = array_values(array_map(static fn (object $row): array => get_object_vars($row), $this->admin->table($table)->orderBy('id')->get()->all()));
        }

        return $rows;
    }

    /** @return array<string, list<string>> every row outside the bin, apart from what an import records about itself */
    private function liveRows(): array
    {
        $rows = [];
        foreach (array_diff(array_keys($this->checksums()), array_map(TableName::resolve(...), self::BOOKKEEPING)) as $table) {
            $live = $this->admin->table($table)
                ->when($this->admin->getSchemaBuilder()->hasColumn($table, 'deleted_at'), static fn ($query) => $query->whereNull('deleted_at'))
                ->get()->map(static fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($live);
            $rows[$table] = $live;
        }

        return $rows;
    }
}
