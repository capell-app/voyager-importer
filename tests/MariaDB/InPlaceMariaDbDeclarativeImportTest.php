<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\MariaDB;

use ArrayObject;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Support\RollbackProvenance;
use Capell\Tests\Fixtures\Models\User;
use Capell\VoyagerImporter\Actions\RunDeclarativeVoyagerImportAction;
use Capell\VoyagerImporter\Models\ImportedRoleAssignment;
use Capell\VoyagerImporter\Models\ImportedRolePermission;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceDeclarativeContributor;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbFixture;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbTestCase;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceSettingsProperty;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceUnregisteredWidget;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Override;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class InPlaceMariaDbDeclarativeImportTest extends InPlaceMariaDbTestCase
{
    public function test_a_dedicated_declarative_import_writes_an_accurate_rollback_report_and_clears_the_permission_cache_after_commit(): void
    {
        // The HTML cache tables exist before the fixture grants, so the restricted writer can read them.
        CapellCore::registerPackage('capell-app/html-cache');
        CapellCore::getPackage('capell-app/html-cache')->installed = true;
        foreach (['2026_05_10_190854_01_create_cached_model_urls_table.php', '2026_05_14_000001_create_stale_cached_urls_table.php', '2026_06_07_000001_add_telemetry_to_cached_model_urls_table.php'] as $migration) {
            (require dirname(__DIR__, 3) . '/html-cache/database/migrations/' . $migration)->up();
        }

        ['admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $environment = InPlaceMariaDbFixture::environment();
        $staleTable = TableName::resolve('stale_cached_urls');
        $admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $environment->database, $staleTable, $environment->writerAccountLiteral()));
        $role = Role::query()->where('name', 'super_admin')->sole();
        Permission::findOrCreate('voyager.fixture.declarative');
        $permission = Permission::query()->where('name', 'voyager.fixture.declarative')->sole();
        $pivotTable = (new ImportedRolePermission)->getTable();
        $admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $environment->database, $pivotTable, $environment->writerAccountLiteral()));
        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        $site = Site::factory()->create();
        $siteId = InPlaceMariaDbFixture::key($site);
        $otherSiteId = InPlaceMariaDbFixture::key(Site::factory()->create());
        $cachedPage = Page::factory()->create(['site_id' => $siteId]);
        foreach ([$siteId, $otherSiteId] as $owner) {
            $admin->table(TableName::resolve('cached_model_urls'))->insert(['url' => '/cached-' . $owner, 'url_hash' => hash('sha256', '/cached-' . $owner), 'path' => '/cached-' . $owner, 'site_id' => $owner, 'cacheable_type' => $cachedPage->getMorphClass(), 'cacheable_id' => $cachedPage->getKey(), 'created_at' => now(), 'updated_at' => now()]);
        }

        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', true);
        Storage::disk('public')->put('voyager/photo.png', $png);
        $media = ['path' => 'voyager/photo.png', 'checksum' => hash('sha256', $png), 'size' => strlen($png)];
        $mediaTable = (new Media)->getTable();
        $admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $environment->database, $mediaTable, $environment->writerAccountLiteral()));
        $contributor = new InPlaceDeclarativeContributor(InPlaceMariaDbFixture::key($role), InPlaceMariaDbFixture::key($permission), $media);
        $source = $admin->table('settings')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        $actorId = InPlaceMariaDbFixture::key($actor);
        $targets = [InPlaceSettingsProperty::class, ImportedRolePermission::class, Media::class];

        $filesBefore = Storage::disk('public')->allFiles();
        [$preview, $executed, $cacheWarmed, $cacheAfter, $rerun, $settingKey, $rolledBack, $staleAfterImport, $filesAfterImport, $importedMediaId, $siteRolledBack, $staleWriteLevels] = InPlaceMariaDbFixture::dedicatedProcess(static function () use ($contributor, $actorId, $targets, $siteId, $otherSiteId, $actor, $staleTable, $mediaTable): array {
            $action = resolve(RunDeclarativeVoyagerImportAction::class);
            $preview = $action->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets);
            $registrar = resolve(PermissionRegistrar::class);
            $registrar->getPermissions();

            $cacheWarmed = $registrar->getCacheRepository()->has($registrar->cacheKey);
            $executed = $action->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets, execute: true, digest: self::text(data_get($preview, 'write_plan_digest')));
            $cacheAfter = $registrar->getCacheRepository()->has($registrar->cacheKey);
            $staleAfterImport = [$siteId => DB::table($staleTable)->where('reason', 'voyager_import')->where('site_id', $siteId)->count(), $otherSiteId => DB::table($staleTable)->where('reason', 'voyager_import')->where('site_id', $otherSiteId)->count()];
            $filesAfterImport = Storage::disk('public')->allFiles();
            $importedMediaId = DB::table($mediaTable)->value('id');
            $again = $action->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets);
            $rerun = $action->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets, execute: true, digest: self::text(data_get($again, 'write_plan_digest')));

            // Stale rows are written only once the guarded reader and writer transactions have committed, so a worker
            // can never re-render from rows the rollback has not yet removed.
            $staleWriteLevels = [];
            DB::listen(static function (QueryExecuted $query) use (&$staleWriteLevels, $staleTable): void {
                if (str_contains($query->sql, $staleTable) && ! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                    $staleWriteLevels[] = [DB::connection('inplace_reader')->transactionLevel(), DB::connection('inplace_writer')->transactionLevel()];
                }
            });

            // A dedicated-process report is rolled back from the same restricted process that wrote it.
            $settingKey = InPlaceMariaDbFixture::key(InPlaceSettingsProperty::query()->where('group', 'fixture')->where('name', 'site_name')->sole());
            $report = ImportRollbackReport::query()->where('uuid', self::text(data_get($executed, 'rollback_reports.global')))->sole();
            $rolledBack = ExecuteImportRollbackAction::run($report, actor: $actor);
            $siteReport = ImportRollbackReport::query()->where('uuid', self::text(data_get($executed, 'rollback_reports.site:' . $siteId)))->sole();
            $siteRolledBack = ExecuteImportRollbackAction::run($siteReport, actor: $actor);

            return [$preview, $executed, $cacheWarmed, $cacheAfter, $rerun, $settingKey, $rolledBack, $staleAfterImport, $filesAfterImport, $importedMediaId, $siteRolledBack, $staleWriteLevels];
        });

        $created = ['created' => 1, 'updated' => 0, 'skipped' => 0, 'conflict' => 0, 'failed' => 0];
        $skipped = ['created' => 0, 'updated' => 0, 'skipped' => 1, 'conflict' => 0, 'failed' => 0];
        $this->assertSame(['setting' => 1, 'role_permission' => 1, 'media' => 1], data_get($preview, 'planned'));
        $this->assertSame($created, data_get($executed, 'entities.setting'));
        $this->assertSame($created, data_get($executed, 'entities.role_permission'));
        $this->assertTrue($cacheWarmed);
        $this->assertFalse($cacheAfter, 'The permission cache must be cleared once the pivot write commits.');
        $this->assertTrue(data_get($executed, 'permissions_changed'));
        $this->assertCount(1, (array) data_get($executed, 'warnings'));
        $this->assertSame($created, data_get($executed, 'entities.media'));
        $this->assertSame(['global', 'site:' . $siteId], array_keys((array) data_get($executed, 'rollback_reports')));
        $mediaReport = ImportRollbackReport::query()->where('uuid', self::text(data_get($executed, 'rollback_reports.site:' . $siteId)))->sole();
        $this->assertSame('media', data_get($mediaReport->provenance, 'entries.0.type'));
        $this->assertSame('created', data_get($mediaReport->provenance, 'entries.0.operation'));
        $this->assertSame($importedMediaId, data_get($mediaReport->provenance, 'entries.0.id'));

        $report = ImportRollbackReport::query()->where('uuid', self::text(data_get($executed, 'rollback_reports.global')))->sole();
        $provenance = $report->provenance;
        $this->assertIsArray($provenance);
        $this->assertCount(1, (array) data_get($provenance, 'entries'));
        $this->assertSame('created', data_get($provenance, 'entries.0.operation'));
        $this->assertSame((string) $settingKey, data_get($provenance, 'entries.0.mapping.target_id'));
        $this->assertSame([null], $report->before_images);
        $this->assertSame(RollbackProvenance::sign($provenance), $report->provenance_signature);
        $this->assertSame(data_get($executed, 'sessions.global'), data_get($provenance, 'session_uuid'));
        $manual = self::text($report->manual_instructions);
        $this->assertStringContainsString($pivotTable, $manual);
        $this->assertStringContainsString('"role_id":' . InPlaceMariaDbFixture::key($role), $manual);
        $this->assertSame(1, $admin->table($pivotTable)->where('role_id', $role->getKey())->where('permission_id', $permission->getKey())->count());

        $this->assertSame($skipped, data_get($rerun, 'entities.setting'));
        $this->assertSame($skipped, data_get($rerun, 'entities.role_permission'));
        $this->assertSame($skipped, data_get($rerun, 'entities.media'));
        $this->assertSame([], data_get($rerun, 'rollback_reports'));
        $this->assertFalse(data_get($rerun, 'permissions_changed'));
        $this->assertSame([], data_get($rerun, 'warnings'));
        $this->assertSame(2, $admin->table(TableName::resolve('import_rollback_reports'))->count());
        $this->assertSame($source, $admin->table('settings')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all());

        // Rolling back the global session removes the imported setting and leaves the pivot for the manual step it names.
        $this->assertSame(1, $rolledBack->deleted);
        $this->assertSame([], $rolledBack->skipped);
        $this->assertSame(0, InPlaceSettingsProperty::query()->where('group', 'fixture')->where('name', 'site_name')->count());
        $this->assertSame(1, $admin->table($pivotTable)->where('role_id', $role->getKey())->where('permission_id', $permission->getKey())->count());
        $this->assertStringContainsString('permission:cache-reset', $manual);

        // The import changed a global setting, so every cached site was marked stale, as was the rollback of it.
        $this->assertSame([$siteId => 1, $otherSiteId => 1], $staleAfterImport);
        $this->assertSame(2, $admin->table($staleTable)->where('reason', 'import_rollback')->count());
        $this->assertNotSame([], $staleWriteLevels);
        $this->assertSame(array_fill(0, count($staleWriteLevels), [0, 0]), $staleWriteLevels);
        $this->assertSame('dedicated-process', data_get(ImportRollbackReport::query()->where('uuid', self::text(data_get($executed, 'rollback_reports.global')))->sole()->provenance, 'write_plan.execution_mode'));

        // Rolling back the site session removes the imported media row and its stored file, never the source file.
        $this->assertSame(1, $siteRolledBack->deleted);
        $this->assertSame([], $siteRolledBack->skipped);
        $this->assertSame(0, Media::query()->withoutGlobalScopes()->count());
        $this->assertCount(count($filesBefore) + 1, $filesAfterImport);
        $this->assertSame($filesBefore, Storage::disk('public')->allFiles());
    }

    public function test_a_dedicated_rollback_attempts_every_purged_media_file_and_names_each_failure_in_one_exception(): void
    {
        ['admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $environment = InPlaceMariaDbFixture::environment();
        $role = Role::query()->where('name', 'super_admin')->sole();
        Permission::findOrCreate('voyager.fixture.declarative');
        $permission = Permission::query()->where('name', 'voyager.fixture.declarative')->sole();
        $pivotTable = (new ImportedRolePermission)->getTable();
        $mediaTable = (new Media)->getTable();
        foreach ([$pivotTable, $mediaTable] as $table) {
            $admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $environment->database, $table, $environment->writerAccountLiteral()));
        }

        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        $siteId = InPlaceMariaDbFixture::key(Site::factory()->create());
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', true);
        $files = [];
        foreach (['voyager/first.png', 'voyager/second.png'] as $path) {
            Storage::disk('public')->put($path, $png);
            $files[] = ['path' => $path, 'checksum' => hash('sha256', $png), 'size' => strlen($png)];
        }

        $contributor = new InPlaceDeclarativeContributor(InPlaceMariaDbFixture::key($role), InPlaceMariaDbFixture::key($permission), $files[0], extraMedia: [$files[1]]);
        $actorId = InPlaceMariaDbFixture::key($actor);
        $targets = [InPlaceSettingsProperty::class, ImportedRolePermission::class, Media::class];
        /** @var ArrayObject<int, mixed> $attempted */
        $attempted = new ArrayObject;

        [$failure, $imported] = InPlaceMariaDbFixture::dedicatedProcess(static function () use ($contributor, $actorId, $targets, $siteId, $actor, $mediaTable, $attempted): array {
            $action = resolve(RunDeclarativeVoyagerImportAction::class);
            $preview = $action->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets);
            $executed = $action->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets, execute: true, digest: self::text(data_get($preview, 'write_plan_digest')));
            $imported = DB::table($mediaTable)->orderBy('id')->get(['id', 'disk'])->map(static fn (object $row): array => (array) $row)->all();
            $report = ImportRollbackReport::query()->where('uuid', self::text(data_get($executed, 'rollback_reports.site:' . $siteId)))->sole();
            // Every stored file refuses removal, as a read-only or detached disk would.
            app()->instance(Filesystem::class, new class(resolve(FilesystemFactory::class), $attempted) extends Filesystem
            {
                /** @param  ArrayObject<int, mixed>  $attempted */
                public function __construct(FilesystemFactory $filesystem, private readonly ArrayObject $attempted)
                {
                    parent::__construct($filesystem);
                }

                #[Override]
                public function removeAllFiles(SpatieMedia $media): void
                {
                    $this->attempted->append($media->getKey());

                    throw new RuntimeException('synthetic removal failure');
                }
            });

            try {
                ExecuteImportRollbackAction::run($report, actor: $actor);
            } catch (RuntimeException $runtimeException) {
                return [$runtimeException, $imported];
            } finally {
                app()->forgetInstance(Filesystem::class);
            }

            return [null, $imported];
        });

        $this->assertCount(2, $imported);
        $this->assertInstanceOf(RuntimeException::class, $failure);
        $message = $failure->getMessage();
        $this->assertStringStartsWith('The rollback has committed, but these purged media files could not be removed: ', $message);
        $this->assertStringNotContainsString('synthetic removal failure', $message);
        foreach ($imported as $row) {
            $this->assertStringContainsString(sprintf('media %s on disk %s at ', (string) $row['id'], (string) $row['disk']), $message);
        }

        $this->assertSame(2, substr_count($message, 'RuntimeException'));
        // Rollback walks its journal newest first, so the order is reversed; every file is still attempted once.
        $this->assertEqualsCanonicalizing(array_map(static fn (array $row): mixed => $row['id'], $imported), $attempted->getArrayCopy());
        $this->assertCount(2, $attempted);
        // The purge itself committed before the files were attempted, so no media rows remain.
        $this->assertSame(0, $admin->table($mediaTable)->count());
    }

    public function test_a_declarative_plan_naming_a_target_its_rollback_cannot_journal_is_refused_at_preview_by_class(): void
    {
        Schema::create('capell_unregistered_widgets', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        ['admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $environment = InPlaceMariaDbFixture::environment();
        $role = Role::query()->where('name', 'super_admin')->sole();
        Permission::findOrCreate('voyager.fixture.declarative');
        $permission = Permission::query()->where('name', 'voyager.fixture.declarative')->sole();
        $pivotTable = (new ImportedRolePermission)->getTable();
        $mediaTable = (new Media)->getTable();
        foreach ([$pivotTable, $mediaTable, 'capell_unregistered_widgets'] as $table) {
            $admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $environment->database, $table, $environment->writerAccountLiteral()));
        }

        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        $siteId = InPlaceMariaDbFixture::key(Site::factory()->create());
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', true);
        Storage::disk('public')->put('voyager/photo.png', $png);
        $media = ['path' => 'voyager/photo.png', 'checksum' => hash('sha256', $png), 'size' => strlen($png)];
        // The widget is not a registered rollback target, so no rollback report could describe its rows.
        $contributor = new InPlaceDeclarativeContributor(InPlaceMariaDbFixture::key($role), InPlaceMariaDbFixture::key($permission), $media, InPlaceUnregisteredWidget::class);
        $actorId = InPlaceMariaDbFixture::key($actor);
        $targets = [InPlaceSettingsProperty::class, ImportedRolePermission::class, Media::class, InPlaceUnregisteredWidget::class];
        $settingsBefore = $admin->table('capell_settings')->count();

        $filesBefore = Storage::disk('public')->allFiles();
        $refusal = InPlaceMariaDbFixture::dedicatedProcess(static function () use ($contributor, $actorId, $targets, $siteId): ?ImportRefusedException {
            try {
                resolve(RunDeclarativeVoyagerImportAction::class)->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets);
            } catch (ImportRefusedException $importRefusedException) {
                return $importRefusedException;
            }

            return null;
        });

        // Refused at preview, before execute could write rows and then fail to sign their rollback provenance.
        $this->assertInstanceOf(ImportRefusedException::class, $refusal);
        $this->assertStringContainsString(InPlaceUnregisteredWidget::class, $refusal->getMessage());
        $this->assertStringContainsString('migration-assistant.rollback_targets', $refusal->getMessage());
        $this->assertSame($settingsBefore, $admin->table('capell_settings')->count());
        $this->assertSame(0, $admin->table($pivotTable)->where('role_id', $role->getKey())->where('permission_id', $permission->getKey())->count());
        $this->assertSame(0, $admin->table($mediaTable)->count());
        $this->assertSame(0, $admin->table('capell_unregistered_widgets')->count());
        foreach (['import_source_keys', 'import_sessions', 'import_rollback_reports'] as $table) {
            $this->assertSame(0, $admin->table(TableName::resolve($table))->count(), $table);
        }

        $this->assertContains('voyager/photo.png', $filesBefore);
        $this->assertSame($filesBefore, Storage::disk('public')->allFiles());
    }

    public function test_a_declarative_import_whose_rollback_report_cannot_be_written_leaves_no_rows_mappings_or_files(): void
    {
        ['admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $environment = InPlaceMariaDbFixture::environment();
        $role = Role::query()->where('name', 'super_admin')->sole();
        Permission::findOrCreate('voyager.fixture.declarative');
        $permission = Permission::query()->where('name', 'voyager.fixture.declarative')->sole();
        $pivotTable = (new ImportedRolePermission)->getTable();
        $assignmentTable = (new ImportedRoleAssignment)->getTable();
        $mediaTable = (new Media)->getTable();
        foreach ([$pivotTable, $assignmentTable, $mediaTable] as $table) {
            $admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $environment->database, $table, $environment->writerAccountLiteral()));
        }

        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        $siteId = InPlaceMariaDbFixture::key(Site::factory()->create());
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', true);
        Storage::disk('public')->put('voyager/photo.png', $png);
        $media = ['path' => 'voyager/photo.png', 'checksum' => hash('sha256', $png), 'size' => strlen($png)];
        $imported = User::factory()->create();
        $importedId = InPlaceMariaDbFixture::key($imported);
        $admin->table('capell_settings')->insert(['group' => 'fixture', 'name' => 'tagline', 'locked' => false, 'payload' => '"Migration default"', 'created_at' => now(), 'updated_at' => now()]);
        $settingBefore = (array) $admin->table('capell_settings')->where('group', 'fixture')->where('name', 'tagline')->sole();
        $contributor = new InPlaceDeclarativeContributor(
            InPlaceMariaDbFixture::key($role),
            InPlaceMariaDbFixture::key($permission),
            $media,
            assignment: ['model_type' => $imported->getMorphClass(), 'model_id' => $importedId],
            adopted: ['id' => (int) $settingBefore['id'], 'before' => ['group' => 'fixture', 'name' => 'tagline', 'locked' => false, 'payload' => '"Migration default"'], 'payload' => '"Imported tagline"'],
        );
        $actorId = InPlaceMariaDbFixture::key($actor);
        $targets = [InPlaceSettingsProperty::class, ImportedRolePermission::class, ImportedRoleAssignment::class, Media::class];
        $settingsBefore = $admin->table('capell_settings')->count();
        $filesBefore = Storage::disk('public')->allFiles();

        // Every class is journalled, so preview passes. Execute then writes every row and fails only when it signs the
        // rollback report: the encrypter keeps the key it was built with, so only the provenance signature misses it.
        // The whole import must go with that failure.
        $failure = InPlaceMariaDbFixture::dedicatedProcess(static function () use ($contributor, $actorId, $targets, $siteId): ?LogicException {
            $action = resolve(RunDeclarativeVoyagerImportAction::class);
            $preview = $action->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets);
            resolve('encrypter');
            $key = config('app.key');
            config(['app.key' => '']);
            try {
                $action->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets, execute: true, digest: self::text(data_get($preview, 'write_plan_digest')));
            } catch (LogicException $logicException) {
                return $logicException;
            } finally {
                config(['app.key' => $key]);
            }

            return null;
        });

        $this->assertInstanceOf(LogicException::class, $failure);
        $this->assertSame('Rollback provenance requires an application key.', $failure->getMessage());
        $this->assertSame($settingsBefore, $admin->table('capell_settings')->count());
        $this->assertSame($settingBefore, (array) $admin->table('capell_settings')->where('id', $settingBefore['id'])->sole());
        $this->assertSame(0, $admin->table($assignmentTable)->where('model_id', $importedId)->count());
        $this->assertSame(0, $admin->table($pivotTable)->where('role_id', $role->getKey())->where('permission_id', $permission->getKey())->count());
        $this->assertSame(0, $admin->table($mediaTable)->count());
        foreach (['import_source_keys', 'import_sessions', 'import_rollback_reports'] as $table) {
            $this->assertSame(0, $admin->table(TableName::resolve($table))->count(), $table);
        }

        $this->assertContains('voyager/photo.png', $filesBefore);
        $this->assertSame($filesBefore, Storage::disk('public')->allFiles());
    }

    public function test_a_dedicated_rollback_keeps_imported_role_assignments_for_the_operator_and_restores_adopted_settings(): void
    {
        ['admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $environment = InPlaceMariaDbFixture::environment();
        $role = Role::query()->where('name', 'super_admin')->sole();
        Permission::findOrCreate('voyager.fixture.declarative');
        $permission = Permission::query()->where('name', 'voyager.fixture.declarative')->sole();
        $pivotTable = (new ImportedRolePermission)->getTable();
        $assignmentTable = (new ImportedRoleAssignment)->getTable();
        $mediaTable = (new Media)->getTable();
        foreach ([$pivotTable, $assignmentTable, $mediaTable] as $table) {
            $admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $environment->database, $table, $environment->writerAccountLiteral()));
        }

        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        $siteId = InPlaceMariaDbFixture::key(Site::factory()->create());
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', true);
        Storage::disk('public')->put('voyager/photo.png', $png);
        $media = ['path' => 'voyager/photo.png', 'checksum' => hash('sha256', $png), 'size' => strlen($png)];

        // A user the import makes a super administrator, and a migration-created setting the import adopts.
        $imported = User::factory()->create();
        $importedId = InPlaceMariaDbFixture::key($imported);
        $admin->table('capell_settings')->insert(['group' => 'fixture', 'name' => 'tagline', 'locked' => false, 'payload' => '"Migration default"', 'created_at' => now(), 'updated_at' => now()]);
        $settingBefore = (array) $admin->table('capell_settings')->where('group', 'fixture')->where('name', 'tagline')->sole();
        $settingId = (int) $settingBefore['id'];
        $contributor = new InPlaceDeclarativeContributor(
            InPlaceMariaDbFixture::key($role),
            InPlaceMariaDbFixture::key($permission),
            $media,
            assignment: ['model_type' => $imported->getMorphClass(), 'model_id' => $importedId],
            adopted: ['id' => $settingId, 'before' => ['group' => 'fixture', 'name' => 'tagline', 'locked' => false, 'payload' => '"Migration default"'], 'payload' => '"Imported tagline"'],
        );
        $actorId = InPlaceMariaDbFixture::key($actor);
        $targets = [InPlaceSettingsProperty::class, ImportedRolePermission::class, ImportedRoleAssignment::class, Media::class];
        $actorAssignments = $admin->table($assignmentTable)->where('model_id', $actorId)->count();

        // One dedicated process pins its writer connection, so the import, rollback and rerun all run inside it.
        [$executed, $afterImport, $rolledBack, $afterRollback, $again] = InPlaceMariaDbFixture::dedicatedProcess(static function () use ($contributor, $actorId, $targets, $siteId, $actor, $assignmentTable, $importedId, $settingId): array {
            $action = resolve(RunDeclarativeVoyagerImportAction::class);
            $import = static function () use ($action, $contributor, $siteId, $actorId, $targets): array {
                $preview = $action->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets);

                return $action->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets, execute: true, digest: self::text(data_get($preview, 'write_plan_digest')));
            };
            $executed = $import();
            $afterImport = [
                'assigned' => DB::table($assignmentTable)->where('model_id', $importedId)->count(),
                'payload' => InPlaceSettingsProperty::query()->whereKey($settingId)->value('payload'),
            ];
            $report = ImportRollbackReport::query()->where('uuid', self::text(data_get($executed, 'rollback_reports.global')))->sole();
            $rolledBack = ExecuteImportRollbackAction::run($report, actor: $actor);
            $afterRollback = [
                'assigned' => DB::table($assignmentTable)->where('model_id', $importedId)->count(),
                'setting' => (array) DB::table('capell_settings')->where('id', $settingId)->sole(),
                'keys' => DB::table(TableName::resolve('import_source_keys'))->whereIn('entity_type', ['user_role', 'adopted_setting'])->count(),
            ];

            return [$executed, $afterImport, $rolledBack, $afterRollback, $import()];
        });

        $this->assertSame(['created' => 1, 'updated' => 0, 'skipped' => 0, 'conflict' => 0, 'failed' => 0], data_get($executed, 'entities.user_role'));
        $this->assertSame(['created' => 0, 'updated' => 1, 'skipped' => 0, 'conflict' => 0, 'failed' => 0], data_get($executed, 'entities.adopted_setting'));
        $this->assertSame(['assigned' => 1, 'payload' => '"Imported tagline"'], $afterImport);

        $report = ImportRollbackReport::query()->where('uuid', self::text(data_get($executed, 'rollback_reports.global')))->sole();
        $types = array_column((array) data_get($report->provenance, 'entries'), 'type');
        $this->assertContains(RollbackProvenance::ROLE_PAIR, $types);
        $this->assertContains('setting', $types);
        $manual = self::text($report->manual_instructions);
        // The role permission row and the role assignment are left to the operator: a grant made again by hand looks the
        // same as the imported one. The adopted setting is undone by the rollback.
        $this->assertStringContainsString($pivotTable, $manual);
        $this->assertStringContainsString($assignmentTable, $manual);
        $this->assertStringNotContainsString('tagline', $manual);
        $this->assertSame(2, data_get($report->summary, 'manual_instructions'));

        $this->assertFalse($rolledBack->rejected);
        $this->assertSame(['grant_kept'], array_column($rolledBack->skipped, 'reason'));
        $this->assertSame(1, $rolledBack->restored);
        $this->assertSame(2, $rolledBack->manualInstructions);
        // The imported super administrator assignment stays for the operator, and the adopted setting is back to its
        // migration default, byte for byte, with both source keys removed.
        $this->assertSame(['assigned' => 1, 'setting' => $settingBefore, 'keys' => 0], $afterRollback);
        // The actor's own assignment is untouched, and the role permission row the rollback cannot remove is still
        // there for the manual step it names.
        $this->assertSame($actorAssignments, $admin->table($assignmentTable)->where('model_id', $actorId)->count());
        $this->assertSame(1, $admin->table($pivotTable)->where('role_id', $role->getKey())->where('permission_id', $permission->getKey())->count());

        // A rerun after the rollback leaves the kept assignment as it is and imports the setting again instead of refusing
        // on a mapping left behind.
        $this->assertSame(1, data_get($again, 'entities.user_role.skipped'));
        $this->assertSame(1, data_get($again, 'entities.adopted_setting.updated'));
    }

    public function test_a_declarative_record_planned_for_another_site_is_refused_before_any_write(): void
    {
        ['admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $environment = InPlaceMariaDbFixture::environment();
        $role = Role::query()->where('name', 'super_admin')->sole();
        Permission::findOrCreate('voyager.fixture.declarative');
        $permission = Permission::query()->where('name', 'voyager.fixture.declarative')->sole();
        $pivotTable = (new ImportedRolePermission)->getTable();
        $mediaTable = (new Media)->getTable();
        foreach ([$pivotTable, $mediaTable] as $table) {
            $admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $environment->database, $table, $environment->writerAccountLiteral()));
        }

        Storage::fake('public');
        config(['media-library.disk_name' => 'public']);
        $siteId = InPlaceMariaDbFixture::key(Site::factory()->create());
        $otherSiteId = InPlaceMariaDbFixture::key(Site::factory()->create());
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', true);
        Storage::disk('public')->put('voyager/photo.png', $png);
        $media = ['path' => 'voyager/photo.png', 'checksum' => hash('sha256', $png), 'size' => strlen($png)];
        // The media record names another site than the one this run was started for.
        $contributor = new InPlaceDeclarativeContributor(InPlaceMariaDbFixture::key($role), InPlaceMariaDbFixture::key($permission), $media, mediaSiteId: $otherSiteId);
        $actorId = InPlaceMariaDbFixture::key($actor);
        $targets = [InPlaceSettingsProperty::class, ImportedRolePermission::class, Media::class];
        $settingsBefore = $admin->table('capell_settings')->count();
        $filesBefore = Storage::disk('public')->allFiles();

        $refusal = InPlaceMariaDbFixture::dedicatedProcess(static function () use ($contributor, $actorId, $targets, $siteId): ?ImportRefusedException {
            try {
                resolve(RunDeclarativeVoyagerImportAction::class)->handle($contributor, 'declarative-fixture', $siteId, $actorId, ['settings'], $targets);
            } catch (ImportRefusedException $importRefusedException) {
                return $importRefusedException;
            }

            return null;
        });

        $this->assertInstanceOf(ImportRefusedException::class, $refusal);
        $this->assertSame('A planned record belongs to a different site than this import run.', $refusal->getMessage());
        $this->assertSame($settingsBefore, $admin->table('capell_settings')->count());
        $this->assertSame(0, $admin->table($pivotTable)->where('role_id', $role->getKey())->where('permission_id', $permission->getKey())->count());
        $this->assertSame(0, $admin->table($mediaTable)->count());
        foreach (['import_source_keys', 'import_sessions', 'import_rollback_reports'] as $table) {
            $this->assertSame(0, $admin->table(TableName::resolve($table))->count(), $table);
        }

        $this->assertSame($filesBefore, Storage::disk('public')->allFiles());
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
