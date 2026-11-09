<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Fixtures\Models\User;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerTestValues;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Spatie\LaravelData\DataCollection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('reports the excluded admin menu and skips other menus when Navigation is absent', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('menus')->insert(['id' => 2, 'name' => 'main']);
    $site = Site::factory()->create();
    $preview = ['--connection' => 'voyager_fixture', '--only' => 'menus', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $preview))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'planned.menus'))->toBe(1);
    expect(Artisan::call('voyager-importer:import', [...$preview, '--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--site-id' => (string) $site->id]))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.menus.skipped'))->toBe(1)
        ->and(data_get($result, 'admin_menus_excluded'))->toBe(1);
});

it('imports nested menus with named route parameters and rolls them back', function (): void {
    CapellCore::registerPackage('capell-app/navigation');
    CapellCore::getPackage('capell-app/navigation')->installed = true;
    foreach (['2026_05_10_190860_01_create_navigations_table.php', '2026_06_04_000001_create_navigation_page_references_table.php'] as $migration) {
        (require dirname(__DIR__, 3) . '/navigation/database/migrations/' . $migration)->up();
    }
    Route::get('/fixture/{slug}', static fn (): string => '')->name('fixture.page');
    Route::getRoutes()->refreshNameLookups();
    $source = VoyagerFixture::load('1.8.0');
    $source->table('menus')->insert(['id' => 2, 'name' => 'main']);
    $source->table('menu_items')->insert([
        ['id' => 2, 'menu_id' => 2, 'title' => 'Parent', 'url' => '/parent', 'parent_id' => null, 'route' => null, 'parameters' => null, 'order' => 1],
        ['id' => 3, 'menu_id' => 2, 'title' => 'Child', 'url' => null, 'parent_id' => 2, 'route' => 'fixture.page', 'parameters' => '{"slug":"child"}', 'order' => 1],
    ]);
    $site = Site::factory()->create();
    Blueprint::factory()->navigation()->default()->create();
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);
    $options = ['--connection' => 'voyager_fixture', '--only' => 'menus', '--json' => true, '--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $session = ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid($output))->firstOrFail();
    $navigation = Navigation::query()->where('key', 'main')->firstOrFail();
    $items = $navigation->items;
    if (! $items instanceof DataCollection) {
        throw new LogicException('Expected a navigation item collection.');
    }
    $items = $items->toArray();
    expect(data_get($items, '0.label'))->toBe('Parent')
        ->and(data_get($items, '0.children.0.label'))->toBe('Child')
        ->and(data_get($items, '0.children.0.data.url'))->toBe('/fixture/child')
        ->and(data_get($output, 'admin_menus_excluded'))->toBe(1);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.menus.skipped'))->toBe(1);
    $rollback = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);
    expect($rollback->skipped)->toBe([])->and($rollback->deleted)->toBe(1);
});

it('preserves external menu links as external navigation items', function (): void {
    CapellCore::registerPackage('capell-app/navigation');
    CapellCore::getPackage('capell-app/navigation')->installed = true;
    foreach (['2026_05_10_190860_01_create_navigations_table.php', '2026_06_04_000001_create_navigation_page_references_table.php'] as $migration) {
        (require dirname(__DIR__, 3) . '/navigation/database/migrations/' . $migration)->up();
    }
    $source = VoyagerFixture::load('1.8.0');
    $source->table('menus')->insert(['id' => 2, 'name' => 'external']);
    $source->table('menu_items')->insert(['id' => 2, 'menu_id' => 2, 'title' => 'External', 'url' => 'https://example.test/path', 'parent_id' => 0, 'order' => 1]);
    $site = Site::factory()->create();
    Blueprint::factory()->navigation()->default()->create();
    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'menus', '--json' => true, '--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--site-id' => (string) $site->id]))->toBe(0);
    $items = Navigation::query()->where('key', 'external')->firstOrFail()->items;
    if (! $items instanceof DataCollection) {
        throw new LogicException('Expected a navigation item collection.');
    }
    $items = $items->toArray();
    expect(data_get($items, '0.type'))->toBe('external_link')->and(data_get($items, '0.data.url'))->toBe('https://example.test/path');
});

it('imports URL-less group items as anchor links instead of refusing the menu', function (): void {
    CapellCore::registerPackage('capell-app/navigation');
    CapellCore::getPackage('capell-app/navigation')->installed = true;
    foreach (['2026_05_10_190860_01_create_navigations_table.php', '2026_06_04_000001_create_navigation_page_references_table.php'] as $migration) {
        (require dirname(__DIR__, 3) . '/navigation/database/migrations/' . $migration)->up();
    }
    $source = VoyagerFixture::load('1.8.0');
    $source->table('menus')->insert(['id' => 2, 'name' => 'grouped']);
    $source->table('menu_items')->insert([
        ['id' => 2, 'menu_id' => 2, 'title' => 'Group', 'url' => '', 'parent_id' => null, 'order' => 1],
        ['id' => 3, 'menu_id' => 2, 'title' => 'Child', 'url' => '/child', 'parent_id' => 2, 'order' => 1],
    ]);
    $site = Site::factory()->create();
    Blueprint::factory()->navigation()->default()->create();
    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'menus', '--json' => true, '--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--site-id' => (string) $site->id]))->toBe(0);
    $items = Navigation::query()->where('key', 'grouped')->firstOrFail()->items;
    if (! $items instanceof DataCollection) {
        throw new LogicException('Expected a navigation item collection.');
    }
    $items = $items->toArray();
    expect(data_get($items, '0.data.url'))->toBe('#')->and(data_get($items, '0.children.0.data.url'))->toBe('/child');
});

it('skips items with unavailable routes and their children only when unmapped data may be skipped', function (): void {
    CapellCore::registerPackage('capell-app/navigation');
    CapellCore::getPackage('capell-app/navigation')->installed = true;
    foreach (['2026_05_10_190860_01_create_navigations_table.php', '2026_06_04_000001_create_navigation_page_references_table.php'] as $migration) {
        (require dirname(__DIR__, 3) . '/navigation/database/migrations/' . $migration)->up();
    }
    $source = VoyagerFixture::load('1.8.0');
    $source->table('menus')->insert(['id' => 2, 'name' => 'legacy']);
    $source->table('menu_items')->insert([
        ['id' => 2, 'menu_id' => 2, 'title' => 'Kept', 'url' => '/kept', 'parent_id' => null, 'route' => null, 'order' => 1],
        ['id' => 3, 'menu_id' => 2, 'title' => 'Gone', 'url' => null, 'parent_id' => null, 'route' => 'legacy.missing', 'order' => 2],
        ['id' => 4, 'menu_id' => 2, 'title' => 'Orphan', 'url' => '/orphan', 'parent_id' => 3, 'route' => null, 'order' => 1],
    ]);
    $site = Site::factory()->create();
    Blueprint::factory()->navigation()->default()->create();
    $options = ['--connection' => 'voyager_fixture', '--only' => 'menus', '--json' => true, '--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--site-id' => (string) $site->id];
    expect(Artisan::call('voyager-importer:import', $options))->not->toBe(0);
    expect(Navigation::query()->where('key', 'legacy')->exists())->toBeFalse();
    expect(Artisan::call('voyager-importer:import', [...$options, '--skip-unmapped' => true]))->toBe(0);
    $items = Navigation::query()->where('key', 'legacy')->firstOrFail()->items;
    if (! $items instanceof DataCollection) {
        throw new LogicException('Expected a navigation item collection.');
    }
    $items = $items->toArray();
    expect($items)->toHaveCount(1)->and(data_get($items, '0.label'))->toBe('Kept');
});

it('refuses a menu whose key is held by a soft-deleted destination navigation', function (): void {
    CapellCore::registerPackage('capell-app/navigation');
    CapellCore::getPackage('capell-app/navigation')->installed = true;
    foreach (['2026_05_10_190860_01_create_navigations_table.php', '2026_06_04_000001_create_navigation_page_references_table.php'] as $migration) {
        (require dirname(__DIR__, 3) . '/navigation/database/migrations/' . $migration)->up();
    }
    $source = VoyagerFixture::load('1.8.0');
    $source->table('menus')->insert(['id' => 2, 'name' => 'trashed']);
    $site = Site::factory()->create();
    $blueprint = Blueprint::factory()->navigation()->default()->create();
    $trashed = Navigation::query()->forceCreate(['key' => 'trashed', 'name' => 'Old', 'site_id' => $site->id, 'language_id' => $site->language_id, 'blueprint_id' => $blueprint->id, 'items' => []]);
    $trashed->delete();
    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'menus', '--json' => true, '--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--site-id' => (string) $site->id]))->not->toBe(0);
    expect(Navigation::query()->where('key', 'trashed')->exists())->toBeFalse()
        ->and(Navigation::onlyTrashed()->where('key', 'trashed')->count())->toBe(1);
});

it('maps menu targets and reports unmapped icon classes without their values', function (): void {
    CapellCore::registerPackage('capell-app/navigation');
    CapellCore::getPackage('capell-app/navigation')->installed = true;
    foreach (['2026_05_10_190860_01_create_navigations_table.php', '2026_06_04_000001_create_navigation_page_references_table.php'] as $migration) {
        (require dirname(__DIR__, 3) . '/navigation/database/migrations/' . $migration)->up();
    }
    $source = VoyagerFixture::load('1.8.0');
    $source->table('menus')->insert(['id' => 2, 'name' => 'main']);
    $source->table('menu_items')->insert(['id' => 2, 'menu_id' => 2, 'title' => 'Link', 'url' => '/link', 'order' => 1, 'target' => '_blank', 'icon_class' => 'synthetic-icon-value']);
    $site = Site::factory()->create();
    Blueprint::factory()->navigation()->default()->create();
    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'menus', '--json' => true, '--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--site-id' => (string) $site->id]))->toBe(0);
    $output = Artisan::output();
    $items = Navigation::query()->where('key', 'main')->firstOrFail()->items;
    if (! $items instanceof DataCollection) {
        throw new LogicException('Expected a navigation item collection.');
    }
    expect(data_get($items->toArray(), '0.data.target'))->toBe('_blank')
        ->and($output)->toContain('menu_items:2:icon_class')->not->toContain('synthetic-icon-value');
});
