<?php

declare(strict_types=1);

use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Actions\CreateDatabaseRollbackReportAction;
use Capell\MigrationAssistant\Data\DatabaseImportWritePlan;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Actions\WriteVoyagerPlannedRecordsAction;
use Capell\VoyagerImporter\Data\VoyagerPlannedRecord;
use Capell\VoyagerImporter\Models\ImportedRoleAssignment;
use Capell\VoyagerImporter\Models\ImportedRolePermission;
use Capell\VoyagerImporter\Support\ConfiguredVoyagerSettingsProperty;
use Capell\VoyagerImporter\Support\VoyagerDeclarativeRollbackJournal;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerOtherModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(UsesIsolatedMigrationDatabase::class);

/**
 * Lower-level writer persistence evidence only. The production orchestration separately
 * validates the physical MariaDB profiles before invoking this writer inside its guard.
 *
 * @return array{DatabaseSourceManifest, ImportSession}
 */
function declarativeWriterFixture(): array
{
    Schema::create('declarative_source', static function (Blueprint $table): void {
        $table->id();
        $table->string('value');
    });
    Schema::create('declarative_settings', static function (Blueprint $table): void {
        $table->id();
        $table->string('group');
        $table->string('name');
        $table->boolean('locked')->default(false);
        $table->text('payload');
        $table->timestamps();
        $table->unique(['group', 'name']);
    });
    config(['settings.default_repository' => 'database', 'settings.repositories.database' => [
        'type' => DatabaseSettingsRepository::class,
        'table' => 'declarative_settings',
        'connection' => null,
    ]]);
    $connection = DB::getDefaultConnection();
    $classes = [ImportedRolePermission::class, ImportedRoleAssignment::class, ConfiguredVoyagerSettingsProperty::class];
    $targets = [];
    foreach ($classes as $class) {
        $targets[$class] = DB::connection()->getTablePrefix() . (new $class)->getTable();
    }

    $plan = new DatabaseImportWritePlan($connection, $connection, $connection, ['declarative_source'], $targets, [], [], [], str_repeat('0', 64), 'dedicated-process');
    $source = DatabaseSourceManifest::preview($connection, ['declarative_source'], 'declarative-unit', $plan);
    $session = ImportSession::query()->create(['kind' => ImportSessionKind::SiteImport, 'source_environment' => 'voyager-db', 'resolution_map' => []]);

    return [$source, $session];
}

/** @return array{role_id: int, permission_id: int} */
function declarativePermissionPivot(): array
{
    $role = Role::findOrCreate('declarative_staff', 'web');
    $permission = Permission::findOrCreate('ViewAny:Page', 'web');

    if (! is_int($role->id) || ! is_int($permission->id)) {
        throw new RuntimeException('The SQLite fixture must generate integer permission keys.');
    }

    return ['role_id' => $role->id, 'permission_id' => $permission->id];
}

it('persists a composite permission pivot once and refuses to resurrect a removed grant', function (): void {
    [$source, $session] = declarativeWriterFixture();
    $attributes = declarativePermissionPivot();
    $record = new VoyagerPlannedRecord('role_permission', ['role', 12, 'permission', 34], ImportedRolePermission::class, $attributes, pivot: true);
    $writer = new WriteVoyagerPlannedRecordsAction;
    $rollback = new VoyagerDeclarativeRollbackJournal;
    $rerun = new VoyagerDeclarativeRollbackJournal;

    expect($writer->handle($source, [$record], ['global' => $session], $rollback)['role_permission']['created'])->toBe(1)
        ->and($rollback->changes('global'))->toBe([])
        ->and($rollback->manual('global'))->toHaveCount(1)
        ->and($rollback->manual('global')[0])->toContain((new ImportedRolePermission)->getTable())
        ->and($rollback->manual('global')[0])->toContain('import source key')
        ->and($rollback->manual('global')[0])->toContain('php artisan permission:cache-reset')
        ->and($rollback->permissionsChanged())->toBeTrue()
        ->and($writer->handle($source, [$record], ['global' => $session], $rerun)['role_permission']['skipped'])->toBe(1)
        ->and($rerun->manual('global'))->toBe([])
        ->and($rerun->permissionsChanged())->toBeFalse()
        ->and(DB::table((new ImportedRolePermission)->getTable())->where($attributes)->count())->toBe(1);
    $key = DB::table(TableName::resolve('import_source_keys'))->sole();
    expect($key->source_key_hash)->toBe(hash('sha256', $source->sourceKey('["role",12,"permission",34]')))
        ->and($key->source_identity)->toBe($source->sourceIdentity);

    DB::table((new ImportedRolePermission)->getTable())->where($attributes)->delete();
    expect(fn (): array => $writer->handle($source, [$record], ['global' => $session]))->toThrow(ImportRefusedException::class, 'was removed')
        ->and(DB::table((new ImportedRolePermission)->getTable())->where($attributes)->count())->toBe(0);
});

it('records no source key for a role assignment that was already there, so removing it by hand never blocks a later import', function (): void {
    [$source, $session] = declarativeWriterFixture();
    $role = Role::findOrCreate('declarative_staff', 'web');
    $attributes = ['role_id' => $role->id, 'model_type' => 'declarative-user', 'model_id' => 41];
    $table = (new ImportedRoleAssignment)->getTable();
    // Kept by an earlier rollback, or granted by hand: identical to the row the import would write.
    DB::table($table)->insert($attributes);
    $record = new VoyagerPlannedRecord('user_role', ['role', 3, 'user', 41], ImportedRoleAssignment::class, $attributes, pivot: true);
    $writer = new WriteVoyagerPlannedRecordsAction;
    $journal = new VoyagerDeclarativeRollbackJournal;

    expect($writer->handle($source, [$record], ['global' => $session], $journal)['user_role']['skipped'])->toBe(1)
        ->and($journal->rolePairs('global'))->toBe([])
        ->and(DB::table(TableName::resolve('import_source_keys'))->count())->toBe(0);

    // The operator removes the grant; the next import grants it again and journals it, instead of refusing on a key.
    DB::table($table)->where($attributes)->delete();
    $again = new VoyagerDeclarativeRollbackJournal;
    expect($writer->handle($source, [$record], ['global' => $session], $again)['user_role']['created'])->toBe(1)
        ->and($again->rolePairs('global'))->toHaveCount(1)
        ->and(DB::table($table)->where($attributes)->count())->toBe(1);
});

it('journals an adopted setting for rollback with its before image and the source key the adoption created', function (): void {
    [$source, $session] = declarativeWriterFixture();
    $before = ['group' => 'site', 'name' => 'notice_message', 'locked' => false, 'payload' => '""'];
    $id = DB::table('declarative_settings')->insertGetId([...$before, 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    $record = new VoyagerPlannedRecord('setting', 7, ConfiguredVoyagerSettingsProperty::class, array_replace($before, ['payload' => '"Imported notice"']), existingId: $id, adoptBefore: $before);
    $rollback = new VoyagerDeclarativeRollbackJournal;

    expect((new WriteVoyagerPlannedRecordsAction)->handle($source, [$record], ['global' => $session], $rollback)['setting']['updated'])->toBe(1);
    $change = $rollback->changes('global')[0] ?? null;
    $key = DB::table(TableName::resolve('import_source_keys'))->sole();
    // No earlier checksums mark the source key as the adoption's own, which the rollback removes after restoring the row.
    expect($rollback->manual('global'))->toBe([])
        ->and($change?->beforeImage['payload'] ?? null)->toBe('""')
        ->and($change?->source?->outcome)->toBe('updated')
        ->and($change?->source?->mapping)->toBe(['id' => $key->id, 'target_class' => ConfiguredVoyagerSettingsProperty::class, 'target_id' => (string) $id, 'source_checksum' => $key->source_checksum, 'target_checksum' => $key->target_checksum, 'previous_source_checksum' => null, 'previous_target_checksum' => null]);
});

it('adopts only the declared settings default without inserting a duplicate natural key, naming an unsignable row for manual restoration', function (): void {
    [$source, $session] = declarativeWriterFixture();
    $before = ['group' => 'site', 'name' => 'notice_message', 'locked' => false, 'payload' => '""'];
    $id = DB::table('declarative_settings')->insertGetId($before);
    $attributes = array_replace($before, ['payload' => '"Imported notice"']);
    $record = new VoyagerPlannedRecord('setting', 7, ConfiguredVoyagerSettingsProperty::class, $attributes, existingId: $id, adoptBefore: $before);
    $rollback = new VoyagerDeclarativeRollbackJournal;

    expect((new WriteVoyagerPlannedRecordsAction)->handle($source, [$record], ['global' => $session], $rollback)['setting']['updated'])->toBe(1)
        ->and($rollback->changes('global'))->toBe([])
        ->and($rollback->manual('global'))->toHaveCount(1)
        ->and($rollback->manual('global')[0])->toContain('#' . $id)
        ->and(DB::table('declarative_settings')->count())->toBe(1)
        ->and(DB::table('declarative_settings')->where('id', $id)->value('payload'))->toBe('"Imported notice"');
    $adoption = data_get($session->refresh()->resolution_map, 'adopted_settings.0');
    expect(data_get($adoption, 'target_id'))->toBe($id)
        ->and(data_get($adoption, 'before_image.payload'))->toBe('""')
        ->and(data_get($adoption, 'before_sha256'))->toHaveLength(64)
        ->and(DB::table(TableName::resolve('import_source_keys'))->sole()->target_id)->toBe((string) $id);
});

it('refuses an edited setting before adoption and leaves its value and provenance untouched', function (): void {
    [$source, $session] = declarativeWriterFixture();
    $before = ['group' => 'site', 'name' => 'notice_message', 'locked' => false, 'payload' => '""'];
    $id = DB::table('declarative_settings')->insertGetId(array_replace($before, ['payload' => '"Editor value"']));
    $record = new VoyagerPlannedRecord('setting', 7, ConfiguredVoyagerSettingsProperty::class, array_replace($before, ['payload' => '"Imported notice"']), existingId: $id, adoptBefore: $before);

    expect(fn (): array => (new WriteVoyagerPlannedRecordsAction)->handle($source, [$record], ['global' => $session]))->toThrow(ImportRefusedException::class, 'differs from its migration default')
        ->and(DB::table('declarative_settings')->where('id', $id)->value('payload'))->toBe('"Editor value"')
        ->and(DB::table(TableName::resolve('import_source_keys'))->count())->toBe(0)
        ->and($session->refresh()->resolution_map)->toBe([]);
});

it('refuses a role assignment that leaves out its team when permission teams are on, before writing it', function (): void {
    [$source, $session] = declarativeWriterFixture();
    config(['permission.teams' => true, 'permission.column_names.team_foreign_key' => 'team_id']);
    $role = Role::findOrCreate('declarative_staff', 'web');
    $attributes = ['role_id' => $role->getKey(), 'model_type' => 'user', 'model_id' => 7];
    $record = new VoyagerPlannedRecord('user_role', [7, 'declarative_staff'], ImportedRoleAssignment::class, $attributes, pivot: true);
    $journal = new VoyagerDeclarativeRollbackJournal;

    // Written without its team, the row would land under the default team while the journal named no team, so the
    // rollback would miss it and leave the imported role in place.
    expect(fn (): array => (new WriteVoyagerPlannedRecordsAction)->handle($source, [$record], ['global' => $session], $journal))
        ->toThrow(ImportRefusedException::class, 'must name exactly its role, model type, model and team')
        ->and(DB::table((new ImportedRoleAssignment)->getTable())->where('model_id', 7)->count())->toBe(0)
        ->and(DB::table(TableName::resolve('import_source_keys'))->count())->toBe(0)
        ->and($journal->rolePairs('global'))->toBe([]);
});

it('refuses undeclared target attributes before persisting a permission grant', function (): void {
    [$source, $session] = declarativeWriterFixture();
    $attributes = declarativePermissionPivot();
    $record = new VoyagerPlannedRecord('role_permission', [12, 34], ImportedRolePermission::class, [...$attributes, 'foreign_attribute' => 'unsafe'], pivot: true);

    expect(fn (): array => (new WriteVoyagerPlannedRecordsAction)->handle($source, [$record], ['global' => $session]))->toThrow(ImportRefusedException::class, 'target schema')
        ->and(DB::table((new ImportedRolePermission)->getTable())->where($attributes)->count())->toBe(0)
        ->and(DB::table(TableName::resolve('import_source_keys'))->count())->toBe(0);
});

it('refuses a reference belonging to another source even when the source key hash matches', function (): void {
    [$source, $session] = declarativeWriterFixture();
    $attributes = declarativePermissionPivot();
    DB::table(TableName::resolve('import_source_keys'))->insert([
        'site_scope' => 'global', 'source_environment' => 'voyager-db', 'source_identity' => str_repeat('1', 64),
        'entity_type' => 'permission', 'source_key_hash' => hash('sha256', $source->sourceKey('34')),
        'target_class' => Permission::class, 'target_id' => (string) $attributes['permission_id'],
        'source_checksum' => str_repeat('2', 64), 'target_checksum' => str_repeat('2', 64), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $record = new VoyagerPlannedRecord('role_permission', [12, 34], ImportedRolePermission::class, ['role_id' => $attributes['role_id']], references: [
        'permission_id' => ['entity' => 'permission', 'key' => 34, 'scope' => 'global', 'class' => Permission::class],
    ], pivot: true);

    expect(fn (): array => (new WriteVoyagerPlannedRecordsAction)->handle($source, [$record], ['global' => $session]))->toThrow(ImportRefusedException::class, 'source reference is unavailable')
        ->and(DB::table((new ImportedRolePermission)->getTable())->where($attributes)->count())->toBe(0)
        ->and(DB::table(TableName::resolve('import_source_keys'))->count())->toBe(1);
});

it('rejects protected reference roots while permitting declared parent and metadata references', function (): void {
    foreach (['id', '_lft', '_rgt', 'created_at', 'updated_at', 'deleted_by', 'password', 'remember_token'] as $root) {
        foreach ([$root, $root . '.nested'] as $field) {
            expect(fn (): VoyagerPlannedRecord => new VoyagerPlannedRecord('page', 7, Page::class, ['site_id' => 1], references: [
                $field => ['entity' => 'page', 'key' => 3, 'scope' => 'site:1', 'class' => Page::class],
            ]))->toThrow(InvalidArgumentException::class, 'protected');
        }
    }

    $record = new VoyagerPlannedRecord('page', 7, Page::class, ['site_id' => 1], references: [
        'parent_id' => ['entity' => 'page', 'key' => 3, 'scope' => 'site:1', 'class' => Page::class],
        'meta.lsp.image_id' => ['entity' => 'media', 'key' => 8, 'scope' => 'site:1', 'class' => Media::class],
    ]);
    expect(array_keys($record->references))->toBe(['parent_id', 'meta.lsp.image_id']);
});

it('refuses a rollback report for a created target that is not a registered rollback target', function (): void {
    Schema::create('other_widgets', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
    $widget = VoyagerOtherModel::query()->forceCreate(['name' => 'Unregistered']);
    $session = ImportSession::query()->create(['kind' => ImportSessionKind::SiteImport, 'source_environment' => 'voyager-db', 'resolution_map' => []]);

    // The declarative run writes its reports inside the import transaction, so this refusal rolls the whole run back.
    expect(fn (): ImportRollbackReport => CreateDatabaseRollbackReportAction::run($session, [new DatabaseRollbackChange($widget, ['name' => 'Before'])]))
        ->toThrow(LogicException::class, 'allowlisted model');
});
