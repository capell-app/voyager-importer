<?php

declare(strict_types=1);

use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerTestValues;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('imports a source redirect and rolls it back', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->statement('CREATE TABLE redirects (id INTEGER, source TEXT, destination TEXT)');
    $db->table('redirects')->insert(['id' => 1, 'source' => '/old', 'destination' => '/new']);
    $site = Site::factory()->create();
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'redirects', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $session = ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid($output))->firstOrFail();
    expect(data_get($output, 'entities.redirects.created'))->toBe(1);
    $url = PageUrl::query()->where('url', '/old')->firstOrFail();
    expect($url->target_url)->toBe('/new')->and($url->isRedirect())->toBeTrue();
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.redirects.skipped'))->toBe(1);
    $result = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);
    expect($result->skipped)->toBe([])->and($result->deleted)->toBe(1);
});

it('rejects a redirect loop without leaving imported redirect rows', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->statement('CREATE TABLE redirects (id INTEGER, source TEXT, destination TEXT)');
    $db->table('redirects')->insert([
        ['id' => 1, 'source' => '/first', 'destination' => '/second'],
        ['id' => 2, 'source' => '/second', 'destination' => '/first'],
    ]);
    $site = Site::factory()->create();
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'redirects', '--site-id' => (string) $site->id, '--json' => true]))->toBe(1)
        ->and(PageUrl::query()->where('site_id', $site->id)->whereIn('url', ['/first', '/second'])->count())->toBe(0);
});
