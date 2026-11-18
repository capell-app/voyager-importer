<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\VoyagerImporter\Tests\Fixtures\RollbackDenyingPagePolicy;
use Capell\VoyagerImporter\Tests\Fixtures\RollbackDenyingRolePolicy;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerTestValues;
use Illuminate\Auth\Access\Gate as AccessGate;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * The test application registers Gate::before callbacks and fixture policies that an installed application does not
 * have. Start from a bare gate, as in a fresh install, so only policies a case registers apply.
 */
beforeEach(function (): void {
    app()->instance(GateContract::class, new AccessGate(app(), static fn (): mixed => auth()->user()));
    Gate::clearResolvedInstance(GateContract::class);
});

/**
 * These cases deliberately install no Gate::before bypass: an installed super administrator holding the rollback
 * permission must be able to revert records whose models have no policy.
 */
function rollbackAuthorisedActor(): User
{
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));

    return $actor;
}

/** @param array<string, mixed> $options */
function rollbackImportSession(array $options): ImportSession
{
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--json' => true, ...$options]))->toBe(0);

    return ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)))->firstOrFail();
}

it('rolls back imported settings and roles, which have no policy, for an authorised global administrator', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('settings')->insert(['id' => 2, 'key' => 'site.title', 'type' => 'text', 'value' => 'Fixture title']);
    $source->table('roles')->insert(['id' => 1, 'name' => 'fixture-editor']);
    $actor = rollbackAuthorisedActor();
    $session = rollbackImportSession(['--only' => 'roles,settings', '--actor-id' => (string) $actor->id]);
    expect(Role::query()->where('name', 'fixture-editor')->exists())->toBeTrue()
        ->and(SettingsProperty::query()->where('group', 'site')->where('name', 'title')->exists())->toBeTrue();

    $result = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);

    expect($result->rejected)->toBeFalse()->and($result->skipped)->toBe([])
        ->and(Role::query()->where('name', 'fixture-editor')->exists())->toBeFalse()
        ->and(SettingsProperty::query()->where('group', 'site')->where('name', 'title')->exists())->toBeFalse();
});

it('still refuses a rollback that a record policy denies', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 1, 'title' => 'Guarded page', 'body' => '<p>Fixture</p>', 'status' => 'ACTIVE']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $actor = rollbackAuthorisedActor();
    $session = rollbackImportSession(['--only' => 'pages', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id]);
    Gate::policy(Page::class, RollbackDenyingPagePolicy::class);

    $result = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);

    expect($result->rejected)->toBeTrue()
        ->and(Page::query()->where('name', 'Guarded page')->exists())->toBeTrue();
});

it('refuses a role rollback that a Shield-style role policy denies', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('roles')->insert(['id' => 1, 'name' => 'fixture-guarded-role']);
    $actor = rollbackAuthorisedActor();
    $session = rollbackImportSession(['--only' => 'roles', '--actor-id' => (string) $actor->id]);
    Gate::policy(Role::class, RollbackDenyingRolePolicy::class);

    $result = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);

    expect($result->rejected)->toBeTrue()
        ->and(Role::query()->where('name', 'fixture-guarded-role')->exists())->toBeTrue()
        ->and(data_get($result->skipped, '0.reason'))->toBe('unauthorized');
});

it('refuses a policy-less global row when the actor is not a global administrator', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('settings')->insert(['id' => 2, 'key' => 'site.title', 'type' => 'text', 'value' => 'Fixture title']);
    $importer = rollbackAuthorisedActor();
    $session = rollbackImportSession(['--only' => 'settings', '--actor-id' => (string) $importer->id]);
    $actor = User::factory()->create();
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));

    $result = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);

    expect($result->rejected)->toBeTrue()
        ->and(SettingsProperty::query()->where('group', 'site')->where('name', 'title')->exists())->toBeTrue()
        ->and(data_get($result->skipped, '0.reason'))->toBe('unauthorized');
});

it('refuses a policy-less site row when the actor lacks permission for that site', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 1, 'title' => 'Site guarded page', 'body' => '<p>Fixture</p>', 'status' => 'ACTIVE']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $importer = rollbackAuthorisedActor();
    $session = rollbackImportSession(['--only' => 'pages', '--site-id' => (string) $site->id, '--actor-id' => (string) $importer->id]);
    expect(Gate::getPolicyFor(Page::class))->toBeNull();
    $actor = User::factory()->create();
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));

    $result = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);

    expect($result->rejected)->toBeTrue()
        ->and(Page::query()->where('name', 'Site guarded page')->exists())->toBeTrue()
        ->and(data_get($result->skipped, '0.reason'))->toBe('unauthorized');
});
