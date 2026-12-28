<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Tests\Fixtures\FakeImportedTableRow;
use Capell\VoyagerImporter\Tests\Fixtures\FakeVoyagerTableContributor;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerTestValues;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(UsesIsolatedMigrationDatabase::class);

it('imports contributor tables idempotently, also after an undo, which leaves rows without a bin', function (): void {
    Schema::create('synthetic_imported_rows', static function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('site_id');
        $table->string('title');
        $table->timestamps();
    });
    config(['migration-assistant.rollback_targets.synthetic_imported_row' => FakeImportedTableRow::class]);
    $this->app->tag([FakeVoyagerTableContributor::class], VoyagerContributorRegistry::TAG);
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('CREATE TABLE fixture_items (id INTEGER, title TEXT, private_extra TEXT)');
    $source->statement('CREATE TABLE fixture_notes (id INTEGER, title TEXT, private_extra TEXT)');
    $source->table('fixture_items')->insert(['id' => 1, 'title' => 'Item', 'private_extra' => 'synthetic-private-value']);
    $source->table('fixture_notes')->insert(['id' => 1, 'title' => 'Note', 'private_extra' => 'synthetic-private-value']);
    $site = Site::factory()->create();
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'tables', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'tables', '--json' => true]))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'planned.tables'))->toBe(2);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $text = Artisan::output();
    $output = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
    $session = ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid($output))->firstOrFail();
    expect(data_get($output, 'entities.tables.created'))->toBe(2)->and($text)->toContain('fixture_items:1:private_extra', 'fixture_notes:1:private_extra')->not->toContain('synthetic-private-value');
    expect(FakeImportedTableRow::query()->where('title', 'ITEM')->exists())->toBeTrue();
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.tables.skipped'))->toBe(2);
    $result = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);
    expect($result->skipped)->toBe([])->and($result->stays)->toBe(['synthetic_imported_row' => 2]);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)->and(FakeImportedTableRow::query()->count())->toBe(2);
});

it('refuses contributor rows with duplicate source identities', function (): void {
    Schema::create('synthetic_imported_rows', static function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('site_id');
        $table->string('title');
        $table->timestamps();
    });
    config(['migration-assistant.rollback_targets.synthetic_imported_row' => FakeImportedTableRow::class]);
    $this->app->tag([FakeVoyagerTableContributor::class], VoyagerContributorRegistry::TAG);
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('CREATE TABLE fixture_items (id INTEGER, title TEXT)');
    $source->statement('CREATE TABLE fixture_notes (id INTEGER, title TEXT)');
    $source->table('fixture_items')->insert([['id' => 1, 'title' => 'First'], ['id' => 1, 'title' => 'Second']]);
    $site = Site::factory()->create();
    $exit = Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'tables', '--site-id' => (string) $site->id, '--json' => true]);
    $session = ImportSession::query()->latest('id')->firstOrFail();
    expect($exit)->not->toBe(0)->and(FakeImportedTableRow::query()->count())->toBe(0)
        ->and($session->failure_reason)->toContain('DuplicateContributorIdentityException');
});
