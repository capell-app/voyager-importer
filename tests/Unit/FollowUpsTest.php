<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\DatabaseSourceIdentity;
use Capell\Navigation\Models\Navigation;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Actions\AssignVoyagerUserRolesAction;
use Capell\VoyagerImporter\Actions\ResolveVoyagerAuthorAction;
use Capell\VoyagerImporter\Support\VoyagerSourceRowException;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Support\NavigationMigrations;
use Composer\Semver\Semver;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(UsesIsolatedMigrationDatabase::class);

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function followUpImport(array $extra = []): array
{
    return ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'fixture', '--json' => true, ...$extra];
}

/** @return array<string, mixed> */
function followUpOutput(): array
{
    $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($decoded));

    return array_combine(array_map(strval(...), array_keys($decoded)), $decoded);
}

function followUpRollbackActor(): User
{
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);

    return $actor;
}

function followUpSite(): Site
{
    $site = Site::factory()->for(Language::factory()->default())->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);

    return $site;
}

/** @return array{0: Site, 1: Language} */
function followUpTranslated(): array
{
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->table('pages')->insert(['id' => 1, 'title' => 'Source', 'slug' => 'source', 'status' => 'ACTIVE', 'body' => 'x']);
    $source->table('translations')->insert([
        ['id' => 1, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 1, 'locale' => 'fr_FR', 'value' => 'Titre'],
        ['id' => 2, 'table_name' => 'pages', 'column_name' => 'slug', 'foreign_key' => 1, 'locale' => 'fr_FR', 'value' => 'Titre-Source'],
    ]);
    $site = followUpSite();
    $language = Language::factory()->create(['code' => 'fr']);
    $existing = Page::factory()->create(['site_id' => $site->id]);
    PageUrl::factory()->create(['site_id' => $site->id, 'language_id' => $language->id, 'url' => '/titre-source', 'pageable_type' => $existing->getMorphClass(), 'pageable_id' => $existing->id]);

    return [$site, $language];
}

function followUpNavigation(): void
{
    CapellCore::registerPackage('capell-app/navigation');
    CapellCore::getPackage('capell-app/navigation')->installed = true;
    NavigationMigrations::run();
    Blueprint::factory()->navigation()->default()->create();
}

it('reconciles legacy alias-based provenance so a blocked site can import again', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->table('pages')->insert(['id' => 102, 'title' => 'Legacy fixture', 'slug' => 'legacy-fixture', 'body' => 'Content', 'status' => 'DRAFT']);
    $site = followUpSite();
    $page = Page::factory()->create(['site_id' => $site->id, 'name' => 'Legacy fixture']);
    ImportSession::query()->create(['source_environment' => 'voyager-db', 'target_type' => 'site', 'target_id' => $site->id, 'kind' => ImportSessionKind::SiteImport, 'status' => ImportSessionStatus::Completed, 'manifest' => ['type' => 'database', 'connection' => 'voyager_fixture', 'tables' => ['pages']]]);
    DB::table('import_source_keys')->insert([
        'site_scope' => 'site:' . $site->id, 'source_environment' => 'voyager-db', 'entity_type' => 'page',
        'source_key_hash' => hash('sha256', 'voyager_fixture:102'), 'target_class' => Page::class,
        'target_id' => (string) $page->id, 'source_checksum' => str_repeat('a', 64), 'target_checksum' => str_repeat('b', 64),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $import = followUpImport(['--only' => 'pages', '--site-id' => (string) $site->id]);
    expect(Artisan::call('voyager-importer:import', $import))->toBe(1);

    $reconcile = ['--connection' => 'voyager_fixture', '--source-label' => 'fixture', '--site-id' => (string) $site->id, '--json' => true];
    expect(Artisan::call('voyager-importer:reconcile-legacy', $reconcile))->toBe(0)
        ->and(followUpOutput())->toMatchArray(['rekeyed' => 1, 'unmatched' => 0, 'sessions' => 1, 'executed' => false])
        ->and(DB::table('import_source_keys')->whereNull('source_identity')->count())->toBe(1);

    expect(Artisan::call('voyager-importer:reconcile-legacy', [...$reconcile, '--execute' => true, '--force' => true, '--no-interaction' => true]))->toBe(0);
    $key = DB::table('import_source_keys')->where('site_scope', 'site:' . $site->id)->firstOrFail();
    expect($key->source_identity)->toBe(DatabaseSourceIdentity::forLabel('fixture'));

    expect(Artisan::call('voyager-importer:import', $import))->toBe(0)
        ->and(Page::query()->where('site_id', $site->id)->where('name', 'Legacy fixture')->count())->toBe(1);
});

it('leaves execution refused when a legacy key matches no source row, until it is forgotten on request', function (): void {
    VoyagerFixture::load('1.8.0');
    $site = Site::factory()->create();
    DB::table('import_source_keys')->insert([
        'site_scope' => 'site:' . $site->id, 'source_environment' => 'voyager-db', 'entity_type' => 'page',
        'source_key_hash' => hash('sha256', 'voyager_fixture:999'), 'target_class' => Page::class,
        'target_id' => '1', 'source_checksum' => str_repeat('a', 64), 'target_checksum' => str_repeat('b', 64),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $reconcile = ['--connection' => 'voyager_fixture', '--source-label' => 'fixture', '--site-id' => (string) $site->id, '--execute' => true, '--force' => true, '--no-interaction' => true];

    expect(Artisan::call('voyager-importer:reconcile-legacy', $reconcile))->toBe(1)
        ->and(DB::table('import_source_keys')->where('source_identity', DatabaseSourceIdentity::forLabel('fixture'))->count())->toBe(0)
        ->and(DB::table('import_source_keys')->count())->toBe(1);

    expect(Artisan::call('voyager-importer:reconcile-legacy', [...$reconcile, '--forget-unmatched' => true]))->toBe(0)
        ->and(DB::table('import_source_keys')->count())->toBe(0);
});

it('journals role assignments so a rollback leaves none on the users and roles it removes', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('roles')->insert([['id' => 1, 'name' => 'seven-editor'], ['id' => 2, 'name' => 'seven-writer']]);
    $source->table('users')->insert(['id' => 1, 'name' => 'U1', 'email' => 'seven-1@example.test', 'password' => 'synthetic']);
    $source->table('user_roles')->insert([['user_id' => 1, 'role_id' => 1], ['user_id' => 1, 'role_id' => 2]]);
    $actor = followUpRollbackActor();

    expect(Artisan::call('voyager-importer:import', followUpImport(['--only' => 'users,roles', '--actor-id' => (string) $actor->id])))->toBe(0);
    $session = ImportSession::query()->where('uuid', followUpOutput()['session'])->firstOrFail();
    $report = ImportRollbackReport::query()->where('import_session_id', $session->id)->firstOrFail();
    $imported = User::query()->where('email', 'seven-1@example.test')->firstOrFail();

    expect(data_get($report->summary, 'entities.model_has_roles.created'))->toBe(2)
        ->and($imported->roles()->count())->toBe(2);
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);

    // The grants are never deleted as grants, but the user and roles they connect were created by the import and go
    // with the rollback, and a grant left on them could pass a privilege to whatever reuses their keys.
    expect($result->rejected)->toBeFalse()->and($result->skipped)->toBe([])
        ->and($result->manualInstructions)->toBe(0)
        ->and(DB::table('model_has_roles')->where('model_id', $imported->id)->count())->toBe(0)
        ->and(Role::query()->whereIn('name', ['seven-editor', 'seven-writer'])->count())->toBe(0)
        ->and($actor->fresh()?->hasRole('super_admin'))->toBeTrue();
});

it('previews navigation key conflicts, naming a key held only by a soft-deleted navigation', function (): void {
    followUpNavigation();
    $source = VoyagerFixture::load('1.8.0');
    $source->table('menus')->insert([['id' => 2, 'name' => 'main'], ['id' => 3, 'name' => 'footer'], ['id' => 4, 'name' => 'free']]);
    $site = Site::factory()->create();
    Navigation::factory()->create(['key' => 'main', 'site_id' => $site->id, 'language_id' => $site->language_id]);
    Navigation::factory()->create(['key' => 'footer', 'site_id' => $site->id, 'language_id' => $site->language_id])->delete();

    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'menus', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0);

    expect(data_get(followUpOutput(), 'navigation_conflicts'))->toBe([
        ['source_id' => '2', 'key' => 'main', 'trashed' => false],
        ['source_id' => '3', 'key' => 'footer', 'trashed' => true],
    ]);
});

it('purges what a rollback created so the same menu can be imported again', function (): void {
    followUpNavigation();
    $source = VoyagerFixture::load('1.8.0');
    $source->table('menus')->insert(['id' => 2, 'name' => 'main']);
    $site = Site::factory()->create();
    $actor = followUpRollbackActor();
    $options = followUpImport(['--only' => 'menus', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id]);

    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $session = ImportSession::query()->where('uuid', followUpOutput()['session'])->firstOrFail();
    $result = ExecuteImportRollbackAction::run(ImportRollbackReport::query()->where('import_session_id', $session->id)->firstOrFail(), actor: $actor);

    expect($result->skipped)->toBe([])->and(Navigation::withTrashed()->where('key', 'main')->exists())->toBeFalse();
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(Navigation::query()->where('key', 'main')->where('site_id', $site->id)->count())->toBe(1);
});

it('imports menus with the navigation blueprint a Navigation install creates, which carries no default flag', function (): void {
    followUpNavigation();
    Blueprint::query()->where('type', 'navigation')->update(['default' => false]);
    $installed = Blueprint::query()->where('type', 'navigation')->sole();
    Blueprint::factory()->navigation()->create(['key' => 'secondary']);
    $source = VoyagerFixture::load('1.8.0');
    $source->table('menus')->insert(['id' => 2, 'name' => 'main']);
    $site = Site::factory()->create();

    expect(Artisan::call('voyager-importer:import', followUpImport(['--only' => 'menus', '--site-id' => (string) $site->id])))->toBe(0)
        ->and(Navigation::query()->where('key', 'main')->where('site_id', $site->id)->value('blueprint_id'))->toBe($installed->id);
});

it('prefers a navigation blueprint flagged as default', function (): void {
    followUpNavigation();
    $flagged = Blueprint::query()->where('type', 'navigation')->sole();
    Blueprint::query()->whereKey($flagged->id)->update(['default' => false]);
    $default = Blueprint::factory()->navigation()->default()->create(['key' => 'flagged']);
    $source = VoyagerFixture::load('1.8.0');
    $source->table('menus')->insert(['id' => 2, 'name' => 'main']);
    $site = Site::factory()->create();

    expect(Artisan::call('voyager-importer:import', followUpImport(['--only' => 'menus', '--site-id' => (string) $site->id])))->toBe(0)
        ->and(Navigation::query()->where('key', 'main')->where('site_id', $site->id)->value('blueprint_id'))->toBe($default->id);
});

it('does not refuse a translations-only rerun over the slug of a soft-deleted source page', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->statement('ALTER TABLE pages ADD COLUMN deleted_at TEXT');
    $source->table('pages')->insert([
        ['id' => 1, 'title' => 'Gone', 'slug' => 'gone', 'status' => 'ACTIVE', 'body' => 'x', 'deleted_at' => '2026-01-01 00:00:00'],
        ['id' => 2, 'title' => 'Live', 'slug' => 'live', 'status' => 'ACTIVE', 'body' => 'x', 'deleted_at' => null],
    ]);
    $source->table('translations')->insert([
        ['id' => 1, 'table_name' => 'pages', 'column_name' => 'slug', 'foreign_key' => 1, 'locale' => 'fr_FR', 'value' => 'taken-gone'],
        ['id' => 2, 'table_name' => 'pages', 'column_name' => 'slug', 'foreign_key' => 2, 'locale' => 'fr_FR', 'value' => 'taken-live'],
    ]);
    $site = followUpSite();
    $language = Language::factory()->create(['code' => 'fr']);
    $existing = Page::factory()->create(['site_id' => $site->id]);
    foreach (['/taken-gone', '/taken-live'] as $url) {
        PageUrl::factory()->create(['site_id' => $site->id, 'language_id' => $language->id, 'url' => $url, 'pageable_type' => $existing->getMorphClass(), 'pageable_id' => $existing->id]);
    }

    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr_FR=fr', '--json' => true]))->toBe(0);

    expect(data_get(followUpOutput(), 'url_conflicts'))->toBe([['entity' => 'translations', 'source_id' => 'pages:2:fr_FR', 'url' => '/taken-live', 'home' => false]]);
});

it('agrees between preview and execute that an empty source has nothing to import', function (): void {
    VoyagerFixture::load('1.8.0');
    $site = followUpSite();

    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0)
        ->and(followUpOutput())->toMatchArray(['nothing_to_import' => true]);

    expect(Artisan::call('voyager-importer:import', followUpImport(['--only' => 'pages', '--site-id' => (string) $site->id, '--json' => false])))->toBe(1)
        ->and(Artisan::output())->toContain('nothing to import')
        ->and(ImportSession::query()->count())->toBe(0);
});

it('asks the schema once per table whether it has an author column', function (): void {
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });
    $session = new ImportSession;
    $action = new ResolveVoyagerAuthorAction;
    $manifest = new ReflectionClass(DatabaseSourceManifest::class)->newInstanceWithoutConstructor();

    $first = $action->handle('pages', 1, 7, new Page, $session, $manifest);
    $afterFirst = $queries;
    $second = $action->handle('pages', 2, 7, new Page, $session, $manifest);

    expect($afterFirst)->toBeGreaterThan(0)->and($queries)->toBe($afterFirst)
        ->and($first['report'])->toBe('pages:1:author_id')->and($second['report'])->toBe('pages:2:author_id');
});

it('marks the target site cached URLs stale once an import has committed', function (): void {
    CapellCore::registerPackage('capell-app/html-cache');
    CapellCore::getPackage('capell-app/html-cache')->installed = true;
    foreach (['2026_05_10_190854_01_create_cached_model_urls_table.php', '2026_05_14_000001_create_stale_cached_urls_table.php', '2026_06_07_000001_add_telemetry_to_cached_model_urls_table.php'] as $migration) {
        (require dirname(__DIR__, 3) . '/html-cache/database/migrations/' . $migration)->up();
    }

    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->table('pages')->insert(['id' => 1, 'title' => 'Cached', 'slug' => 'cached', 'status' => 'ACTIVE', 'body' => 'x']);
    $site = followUpSite();
    $other = Site::factory()->create();
    $cached = Page::factory()->create(['site_id' => $site->id]);
    foreach ([$site, $other] as $owner) {
        DB::table('cached_model_urls')->insert(['url' => '/cached-' . $owner->id, 'url_hash' => hash('sha256', '/cached-' . $owner->id), 'path' => '/cached-' . $owner->id, 'site_id' => $owner->id, 'cacheable_type' => $cached->getMorphClass(), 'cacheable_id' => $cached->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    expect(Artisan::call('voyager-importer:import', followUpImport(['--only' => 'pages', '--site-id' => (string) $site->id])))->toBe(0);

    expect(DB::table('stale_cached_urls')->where('site_id', $site->id)->where('reason', 'voyager_import')->count())->toBe(1)
        ->and(DB::table('stale_cached_urls')->where('site_id', $other->id)->count())->toBe(0);

    DB::table('stale_cached_urls')->delete();
    $options = followUpImport(['--only' => 'pages', '--site-id' => (string) $site->id]);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(DB::table('stale_cached_urls')->count())->toBe(0);

    $source->table('pages')->where('id', 1)->update(['slug' => 'renamed']);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.pages.skipped'))->toBe(1)
        ->and(data_get($result, 'changed_records'))->toBeGreaterThan(0)
        ->and(DB::table('stale_cached_urls')->where('site_id', $site->id)->count())->toBe(1)
        ->and(DB::table('stale_cached_urls')->where('site_id', $other->id)->count())->toBe(0);
});

it('marks every cached site stale once a global settings import has committed', function (): void {
    CapellCore::registerPackage('capell-app/html-cache');
    CapellCore::getPackage('capell-app/html-cache')->installed = true;
    foreach (['2026_05_10_190854_01_create_cached_model_urls_table.php', '2026_05_14_000001_create_stale_cached_urls_table.php', '2026_06_07_000001_add_telemetry_to_cached_model_urls_table.php'] as $migration) {
        (require dirname(__DIR__, 3) . '/html-cache/database/migrations/' . $migration)->up();
    }

    VoyagerFixture::load('1.8.0');
    $site = followUpSite();
    $other = Site::factory()->create();
    $cached = Page::factory()->create(['site_id' => $site->id]);
    foreach ([$site, $other] as $owner) {
        DB::table('cached_model_urls')->insert(['url' => '/cached-' . $owner->id, 'url_hash' => hash('sha256', '/cached-' . $owner->id), 'path' => '/cached-' . $owner->id, 'site_id' => $owner->id, 'cacheable_type' => $cached->getMorphClass(), 'cacheable_id' => $cached->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    // A URL cached without a site still renders global settings.
    DB::table('cached_model_urls')->insert(['url' => '/cached-global', 'url_hash' => hash('sha256', '/cached-global'), 'path' => '/cached-global', 'site_id' => null, 'cacheable_type' => $cached->getMorphClass(), 'cacheable_id' => $cached->id, 'created_at' => now(), 'updated_at' => now()]);

    expect(Artisan::call('voyager-importer:import', followUpImport(['--only' => 'settings'])))->toBe(0);

    expect(DB::table('stale_cached_urls')->whereNull('site_id')->where('url', '/cached-global')->where('reason', 'voyager_import')->count())->toBe(1)
        ->and(DB::table('stale_cached_urls')->where('site_id', $site->id)->where('reason', 'voyager_import')->count())->toBe(1)
        ->and(DB::table('stale_cached_urls')->where('site_id', $other->id)->where('reason', 'voyager_import')->count())->toBe(1);

    DB::table('stale_cached_urls')->delete();
    expect(Artisan::call('voyager-importer:import', followUpImport(['--only' => 'settings'])))->toBe(0)
        ->and(DB::table('stale_cached_urls')->count())->toBe(0);
});

it('shows translated slugs in conflict reports because slugs are public routes, not customer data', function (): void {
    [$site] = followUpTranslated();

    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'pages,translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr_FR=fr']))->toBe(0)
        ->and(Artisan::output())->toContain('/Titre-Source');
});

it('labels a failing user_roles pair by its own source table', function (): void {
    $user = new class extends Model
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;
    };
    $user->setAttribute('id', 1);

    $failure = null;
    try {
        (new AssignVoyagerUserRolesAction)->handle(['1' => $user], [], ['1' => [1]], ['1' => false], 'user_roles');
    } catch (VoyagerSourceRowException $voyagerSourceRowException) {
        $failure = $voyagerSourceRowException;
    }

    expect($failure)->toBeInstanceOf(VoyagerSourceRowException::class)->and($failure?->entity)->toBe('user_roles');
});

it('refuses to journal a role assignment when permission teams are on and the team key is unknown', function (): void {
    config(['permission.teams' => true, 'permission.column_names.team_foreign_key' => '']);
    $user = User::factory()->create();
    $role = Role::query()->create(['name' => 'teamed-role', 'guard_name' => 'web']);

    expect(fn (): array => (new AssignVoyagerUserRolesAction)->handle(['1' => $user], ['1' => $role], ['1' => 1], ['1' => false]))
        ->toThrow(ImportRefusedException::class, 'team key');
});

it('requires the migration-assistant release that journals in-place role pairs and adopted settings', function (): void {
    $root = dirname(__DIR__, 3);
    $required = data_get(capell_json_file_array($root . '/voyager-importer/composer.json'), 'require.capell-app/migration-assistant');

    // 1.0.55 is the last migration-assistant release before in-place rollback reports journalled role pairs with
    // their source keys and adopted settings; the release planner publishes it next as a patch, so the floor is that
    // patch, not capell.json's declared version. An older release refuses in-place role pairs when signing the report.
    throw_unless(is_string($required), RuntimeException::class, 'voyager-importer must require capell-app/migration-assistant.');

    expect(Semver::satisfies('1.0.55', $required))->toBeFalse()
        ->and(Semver::satisfies('1.0.56', $required))->toBeTrue();
});

it('reports a re-keyed collision on its own and fails, instead of counting it as forgotten', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->table('pages')->insert(['id' => 5, 'title' => 'Clash', 'slug' => 'clash', 'body' => 'x', 'status' => 'DRAFT']);
    $site = followUpSite();
    $row = ['site_scope' => 'site:' . $site->id, 'source_environment' => 'voyager-db', 'entity_type' => 'page', 'target_class' => Page::class, 'target_id' => '1', 'source_checksum' => str_repeat('a', 64), 'target_checksum' => str_repeat('b', 64), 'created_at' => now(), 'updated_at' => now()];
    DB::table('import_source_keys')->insert([
        [...$row, 'source_key_hash' => hash('sha256', 'voyager_fixture:5'), 'source_identity' => null],
        [...$row, 'source_key_hash' => hash('sha256', DatabaseSourceIdentity::forLabel('fixture') . ':5'), 'source_identity' => DatabaseSourceIdentity::forLabel('fixture')],
    ]);

    expect(Artisan::call('voyager-importer:reconcile-legacy', ['--connection' => 'voyager_fixture', '--source-label' => 'fixture', '--site-id' => (string) $site->id, '--forget-unmatched' => true, '--json' => true]))->toBe(1)
        ->and(followUpOutput())->toMatchArray(['collisions' => 1, 'unmatched' => 0, 'forgotten' => 0, 'rekeyed' => 0]);
});
