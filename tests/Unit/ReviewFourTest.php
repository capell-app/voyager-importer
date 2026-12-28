<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Actions\RegisterDatabaseSourceLabelAction;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Exceptions\DatabaseImportFailureException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Support\VoyagerDbImportExecutor;
use Capell\VoyagerImporter\Tests\Fixtures\FakeGlobalRow;
use Capell\VoyagerImporter\Tests\Fixtures\FakeImportedTableRow;
use Capell\VoyagerImporter\Tests\Fixtures\FakePageRef;
use Capell\VoyagerImporter\Tests\Fixtures\MixedScopeVoyagerContributor;
use Capell\VoyagerImporter\Tests\Fixtures\PageRefVoyagerContributor;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerTestValues;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(UsesIsolatedMigrationDatabase::class);

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function reviewFourOptions(array $extra = []): array
{
    return ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'review-four', '--json' => true, ...$extra];
}

function reviewFourSite(): Site
{
    $site = Site::factory()->for(Language::factory()->default())->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);

    return $site;
}

it('names a permission granted to an existing role by its destination keys, so the rollback recounts it', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('roles')->insert(['id' => 7, 'name' => 'fixture-existing']);
    $source->table('permissions')->insert([['id' => 31, 'key' => 'browse_pages'], ['id' => 32, 'key' => 'edit_pages']]);
    $source->table('permission_role')->insert([['role_id' => 7, 'permission_id' => 31], ['role_id' => 7, 'permission_id' => 32]]);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);
    $import = static function () use ($actor): ImportSession {
        $exit = Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'roles', '--actor-id' => (string) $actor->id]));
        $output = Artisan::output();
        expect($exit)->toBe(0, $output);

        return ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid(json_decode($output, true, flags: JSON_THROW_ON_ERROR)))->firstOrFail();
    };
    $import();
    $role = Role::findByName('fixture-existing');
    $browse = Permission::findByName('browse_pages');
    $edit = Permission::findByName('edit_pages');
    // Re-importing into the role the first run created grants both permissions again; the rollback of that run keeps
    // the role, so each grant is left for manual removal.
    $role->revokePermissionTo([$browse, $edit]);
    $report = $import()->rollbackReports()->firstOrFail();
    // The destination keys, never the source identities 7, 31 and 32.
    expect(data_get($report->provenance, 'manual'))->toEqualCanonicalizing([
        ['table' => 'role_has_permissions', 'row' => ['role_id' => $role->getKey(), 'permission_id' => $browse->getKey()]],
        ['table' => 'role_has_permissions', 'row' => ['role_id' => $role->getKey(), 'permission_id' => $edit->getKey()]],
    ]);

    // Revoked by hand after the import, so only the other grant still needs a manual step.
    $role->revokePermissionTo($edit);
    $rollback = ExecuteImportRollbackAction::run($report, actor: $actor, dryRun: true);

    expect($rollback->rejected)->toBeFalse()->and($rollback->manualInstructions)->toBe(1);
});

it('drops a user avatar the destination cannot store and reports it as unmapped', function (): void {
    expect(Schema::hasColumn('users', 'avatar'))->toBeFalse();
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 10053, 'name' => 'Avatar User', 'email' => 'avatar@example.test', 'password' => 'synthetic', 'avatar' => 'users/photo.png']);
    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'users'])))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.users.created'))->toBe(1)
        ->and(data_get($result, 'unmapped_fields'))->toContain('users:10053:avatar')
        ->and(User::query()->where('email', 'avatar@example.test')->exists())->toBeTrue();
});

it('imports no roles into an application that has roles of its own', function (): void {
    config(['capell.install.mode' => 'embedded']);
    $source = VoyagerFixture::load('1.8.0');
    $source->table('roles')->insert(['id' => 1, 'name' => 'fixture-editor']);

    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'roles'])))->toBe(1)
        ->and(Artisan::output())->toContain('Roles cannot be imported here')
        ->and(Role::query()->where('name', 'fixture-editor')->exists())->toBeFalse();
});

it('imports duplicate permission keys once and maps every duplicate id to the same permission', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('roles')->insert(['id' => 1, 'name' => 'fixture-editor']);
    $source->table('permissions')->insert([['id' => 10, 'key' => 'browse_pages'], ['id' => 11, 'key' => 'browse_pages'], ['id' => 12, 'key' => 'edit_pages']]);
    $source->table('permission_role')->insert([['role_id' => 1, 'permission_id' => 11], ['role_id' => 1, 'permission_id' => 12]]);
    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'roles'])))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.permissions.created'))->toBe(2)
        ->and(data_get($result, 'entities.permissions.skipped'))->toBe(1)
        ->and(data_get($result, 'unmapped_fields'))->toContain('permissions:11:skipped (duplicate source key)')
        ->and(Permission::query()->where('name', 'browse_pages')->count())->toBe(1);
    $role = Role::query()->where('name', 'fixture-editor')->firstOrFail();
    expect($role->hasPermissionTo('browse_pages'))->toBeTrue()->and($role->hasPermissionTo('edit_pages'))->toBeTrue();
});

it('fails a user import on a non-email unique violation and names the cause without row values', function (): void {
    User::factory()->create(['name' => 'synthetic-secret-name', 'email' => 'existing-unique@example.test']);
    DB::statement('CREATE UNIQUE INDEX synthetic_users_name_unique ON users(name)');
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 7, 'name' => 'synthetic-secret-name', 'email' => 'fixture@example.test', 'password' => 'synthetic']);
    Exceptions::fake();
    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'users'])))->toBe(1);
    $output = Artisan::output();
    expect($output)->toContain('Illuminate\Database\UniqueConstraintViolationException', 'SQLSTATE')
        ->and($output)->toContain('Source users row 7')
        ->and($output)->not->toContain('synthetic-secret-name')
        ->and($output)->not->toContain('fixture@example.test');
    $session = ImportSession::query()->latest('id')->firstOrFail();
    expect($session->status)->toBe(ImportSessionStatus::Failed)
        ->and($session->failure_reason)->toContain('UniqueConstraintViolationException')->not->toContain('synthetic-secret-name');
    // The reported exception is the sanitised one: no previous chain, so no bound row values reach the logs.
    Exceptions::assertReported(static fn (DatabaseImportFailureException $exception): bool => $exception->context === ['entity' => 'users', 'source_id' => '7']
        && $exception->getPrevious() === null
        && str_contains($exception->getMessage(), 'session ' . (is_scalar($session->getKey()) ? $session->getKey() : '')));
});

it('refuses a source user whose email differs only in case from a user imported earlier in the run', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert([
        ['id' => 1, 'name' => 'First', 'email' => 'Mixed@example.test', 'password' => 'synthetic'],
        ['id' => 2, 'name' => 'Second', 'email' => 'mixed@example.test', 'password' => 'synthetic'],
    ]);
    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'users'])))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.users.created'))->toBe(1)->and(data_get($result, 'entities.users.conflict'))->toBe(1)
        ->and(User::query()->whereRaw('LOWER(email) = ?', ['mixed@example.test'])->count())->toBe(1);
});

it('refuses a source label that now points at a different server unless it is repointed', function (): void {
    VoyagerFixture::load('1.8.0')->table('settings')->insert(['id' => 5, 'key' => 'site.title', 'value' => 'One', 'type' => 'text', 'group' => 'Site']);
    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'settings'])))->toBe(0);
    // Same connection config, but a different database server behind it.
    VoyagerFixture::load('1.8.0')->table('settings')->insert(['id' => 5, 'key' => 'site.title', 'value' => 'Two', 'type' => 'text', 'group' => 'Site']);
    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'settings'])))->toBe(1)
        ->and(Artisan::output())->toContain('bound to a different database server');
    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'settings', '--repoint-source' => true])))->toBe(0);
});

it('refuses to resume a session whose label was repointed to another server', function (): void {
    VoyagerFixture::load('1.8.0')->table('settings')->insert(['id' => 5, 'key' => 'site.title', 'value' => 'One', 'type' => 'text', 'group' => 'Site']);
    resolve(RegisterDatabaseSourceLabelAction::class)->handle('review-four', 'voyager_fixture', false, false);
    $session = ImportSession::query()->create([
        'source_environment' => 'voyager-db',
        'kind' => ImportSessionKind::SiteImport,
        'status' => ImportSessionStatus::Validated,
        'manifest' => DatabaseSourceManifest::preview('voyager_fixture', ['settings'], 'review-four')->toArray(),
        'resolution_map' => ['only' => ['settings']],
    ]);
    config(['database.connections.voyager_other' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    resolve(RegisterDatabaseSourceLabelAction::class)->handle('review-four', 'voyager_other', true, false);

    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--session' => $session->uuid, '--json' => false])))->toBe(1)
        ->and(Artisan::output())->toContain('repointed to a different database server');
    expect(fn () => resolve(VoyagerDbImportExecutor::class)->execute($session->refresh()))->toThrow(DatabaseImportFailureException::class);
    expect(SettingsProperty::query()->count())->toBe(0);
});

it('imports only the contributed tables that match the session scope and ignores absent ones', function (): void {
    foreach (['synthetic_imported_rows' => true, 'synthetic_global_rows' => false] as $name => $siteScoped) {
        Schema::create($name, static function (TableBlueprint $table) use ($siteScoped): void {
            $table->id();
            if ($siteScoped) {
                $table->unsignedBigInteger('site_id');
            }
            $table->string('title');
            $table->timestamps();
        });
    }
    config(['migration-assistant.rollback_targets.synthetic_imported_row' => FakeImportedTableRow::class, 'migration-assistant.rollback_targets.synthetic_global_row' => FakeGlobalRow::class]);
    $this->app->tag([MixedScopeVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('CREATE TABLE fixture_items (id INTEGER, title TEXT)');
    $source->statement('CREATE TABLE fixture_global (id INTEGER, title TEXT)');
    $source->table('fixture_items')->insert(['id' => 1, 'title' => 'Site row']);
    $source->table('fixture_global')->insert(['id' => 1, 'title' => 'Global row']);
    $site = Site::factory()->create();

    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'tables', '--site-id' => (string) $site->id])))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.tables.created'))->toBe(1)->and(data_get($result, 'skipped_tables'))->toBe(['fixture_global'])
        ->and(FakeImportedTableRow::query()->count())->toBe(1)->and(FakeGlobalRow::query()->count())->toBe(0);

    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'tables'])))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.tables.created'))->toBe(1)->and(data_get($result, 'skipped_tables'))->toBe(['fixture_items'])
        ->and(FakeGlobalRow::query()->where('title', 'Global row')->exists())->toBeTrue();
});

it('routes a translated slug at its own URL and removes it on rollback', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->table('pages')->insert(['id' => 62, 'title' => 'Source page', 'body' => 'Source body', 'status' => 'DRAFT']);
    $db->table('translations')->insert([
        ['id' => 1, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 62, 'locale' => 'fr_FR', 'value' => 'Titre'],
        ['id' => 2, 'table_name' => 'pages', 'column_name' => 'slug', 'foreign_key' => 62, 'locale' => 'fr_FR', 'value' => 'titre-page'],
    ]);
    $site = reviewFourSite();
    $language = Language::factory()->create(['code' => 'fr']);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);
    $options = reviewFourOptions(['--only' => 'pages,translations', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id, '--locale-map' => 'fr_FR=fr']);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $page = Page::query()->where('name', 'Source page')->firstOrFail();
    $url = PageUrl::query()->where('site_id', $site->id)->where('language_id', $language->id)->where('url', '/titre-page')->firstOrFail();
    expect($url->pageable_id)->toBe($page->id)->and($url->pageable_type)->toBe($page->getMorphClass())->and((bool) $url->getAttribute('status'))->toBeTrue();

    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $session = ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid($output))->firstOrFail();
    $rollback = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);
    expect($rollback->skipped)->toBe([])
        ->and(PageUrl::query()->where('url', '/titre-page')->exists())->toBeFalse();
});

it('fails the import when a translated slug collides with an existing URL, as it does for pages', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->table('pages')->insert(['id' => 62, 'title' => 'Source page', 'body' => 'Source body', 'status' => 'DRAFT']);
    $db->table('translations')->insert([['id' => 2, 'table_name' => 'pages', 'column_name' => 'slug', 'foreign_key' => 62, 'locale' => 'fr_FR', 'value' => 'taken']]);
    $site = reviewFourSite();
    $language = Language::factory()->create(['code' => 'fr']);
    $other = Page::factory()->create(['site_id' => $site->id]);
    PageUrl::factory()->create(['site_id' => $site->id, 'language_id' => $language->id, 'url' => '/taken', 'pageable_type' => $other->getMorphClass(), 'pageable_id' => $other->id]);
    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'pages,translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr_FR=fr'])))->toBe(1)
        ->and(Artisan::output())->toContain('Nothing was written', 'translations pages:62:fr_FR')
        ->and(PageUrl::query()->where('url', '/taken')->count())->toBe(1);
});

it('lets a contributor converter map a foreign key to the imported page', function (): void {
    Schema::create('synthetic_page_refs', static function (TableBlueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('site_id');
        $table->unsignedBigInteger('page_id')->nullable();
        $table->string('title');
        $table->timestamps();
    });
    config(['migration-assistant.rollback_targets.synthetic_page_ref' => FakePageRef::class]);
    $this->app->tag([PageRefVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('CREATE TABLE fixture_refs (id INTEGER, page_id INTEGER, title TEXT)');
    $source->table('pages')->insert(['id' => 5, 'title' => 'Referenced', 'body' => 'Body', 'status' => 'DRAFT']);
    $source->table('fixture_refs')->insert([['id' => 1, 'page_id' => 5, 'title' => 'Linked'], ['id' => 2, 'page_id' => 404, 'title' => 'Dangling']]);
    $site = reviewFourSite();
    expect(Artisan::call('voyager-importer:import', reviewFourOptions(['--only' => 'pages,tables', '--site-id' => (string) $site->id])))->toBe(0);
    $page = Page::query()->where('name', 'Referenced')->firstOrFail();
    expect(FakePageRef::query()->where('title', 'Linked')->firstOrFail()->getAttribute('page_id'))->toBe($page->id)
        ->and(FakePageRef::query()->where('title', 'Dangling')->firstOrFail()->getAttribute('page_id'))->toBeNull();
});

it('imports a Voyager page with nullable fields and names the column it refuses otherwise', function (): void {
    $source = VoyagerFixture::load('lsp-schema');
    $source->table('pages')->insert(['id' => 1, 'title' => 'Plain', 'slug' => 'plain', 'status' => 'INACTIVE', 'body' => null, 'excerpt' => null, 'image' => null, 'meta_title' => null, 'meta_description' => null, 'meta_keywords' => null, 'author_id' => null]);
    $source->table('pages')->insert(['id' => 2, 'title' => 'Authored', 'slug' => 'authored', 'status' => 'ACTIVE', 'body' => '<p>Hello</p>', 'excerpt' => 'Summary', 'author_id' => 99]);
    $site = reviewFourSite();
    $plain = reviewFourOptions(['--only' => 'pages', '--site-id' => (string) $site->id]);

    expect(Artisan::call('voyager-importer:import', $plain))->toBe(1)
        ->and(Artisan::output())->toContain('Source page column "excerpt"')->and(Artisan::output())->not->toContain('Summary');
    expect(Page::query()->where('site_id', $site->id)->count())->toBe(0);

    expect(Artisan::call('voyager-importer:import', [...$plain, '--skip-unmapped' => true]))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.pages.created'))->toBe(2)
        ->and(data_get($result, 'unmapped_fields'))->toContain('pages:2:author_id', 'pages:2:excerpt')
        ->and(PageUrl::query()->where('url', '/plain')->exists())->toBeTrue();
});
