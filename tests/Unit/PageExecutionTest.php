<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Contracts\PageImportDestination;
use Capell\MigrationAssistant\Data\ImportDestinationData;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Tests\Fixtures\FakeVoyagerContributor;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerTestValues;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(UsesIsolatedMigrationDatabase::class);

it('imports a page with its content and skips it on a repeated execution', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 41, 'title' => 'Synthetic page', 'body' => '<p>Example content</p>', 'status' => 'PUBLISHED']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--publish-from-source-status' => true, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.pages.created'))->toBe(1);
    $page = Page::query()->where('site_id', $site->id)->where('name', 'Synthetic page')->firstOrFail();
    $translation = Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->firstOrFail();
    expect($translation->title)->toBe('Synthetic page')->and($translation->content)->toBe('<p>Example content</p>');
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.pages.skipped'))->toBe(1);
});

it('brings pages in unpublished for somebody who may write on the site but not publish', function (): void {
    // Bug caught: the import never asked whether this person may publish, so their pages went live.
    VoyagerFixture::load('1.8.0')->table('pages')->insert(['id' => 44, 'title' => 'Written by an author', 'body' => '<p>Fixture</p>', 'status' => 'PUBLISHED']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    foreach (['Create:Page', 'Update:Page', CapellPermission::PublishPage->name()] as $right) {
        Permission::findOrCreate($right, 'web');
    }

    $writer = Role::findOrCreate('writer', 'web');
    $writer->syncPermissions(['Create:Page', 'Update:Page']);
    $author = User::factory()->createOne();
    $author->assignRoleForSite($site, $writer);

    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--actor-id' => (string) $author->id, '--publish-from-source-status' => true, '--json' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('may write on this site but not publish')
        ->and(Page::query()->withoutGlobalScopes()->where('name', 'Written by an author')->sole()->isDraftSentinel())->toBeTrue();
});

it('rolls back the created page and its translation', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 42, 'title' => 'Rollback page', 'body' => '<p>Fixture</p>', 'status' => 'DRAFT']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $session = ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid($output))->firstOrFail();
    $report = $session->rollbackReports()->firstOrFail();
    $result = ExecuteImportRollbackAction::run($report, actor: $actor);
    expect($result->skipped)->toBe([])->and($result->deleted)->toBe(2)
        ->and(Page::query()->where('name', 'Rollback page')->exists())->toBeFalse()
        ->and(Translation::query()->where('title', 'Rollback page')->exists())->toBeFalse();
});

it('imports a page URL as a tracked, reversible target', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->table('pages')->insert(['id' => 43, 'title' => 'URL fixture', 'body' => '<p>Fixture</p>', 'status' => 'ACTIVE', 'slug' => 'fixture-page']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $session = ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid($output))->firstOrFail();
    $page = Page::query()->where('name', 'URL fixture')->firstOrFail();
    expect(PageUrl::query()->where('pageable_id', $page->id)->where('url', '/fixture-page')->where('status', true)->exists())->toBeTrue();
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.pages.skipped'))->toBe(1);
    $result = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);
    expect($result->skipped)->toBe([])->and($result->deleted)->toBe(3)
        ->and(PageUrl::query()->where('url', '/fixture-page')->exists())->toBeFalse();

    // The page waits in the bin and does not hold its address, so the same import runs again.
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.pages.created'))->toBe(1)
        ->and(PageUrl::query()->where('url', '/fixture-page')->sole()->pageable_id)->not->toBe($page->id)
        ->and(Page::query()->onlyTrashed()->whereKey($page->id)->exists())->toBeTrue();
});

it('preserves the source slug and actor when saving the imported translation', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->table('pages')->insert(['id' => 113, 'title' => 'Synthetic title', 'body' => 'Content', 'status' => 'DRAFT', 'slug' => 'synthetic-url']);
    $site = Site::factory()->create();
    $actor = User::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id, '--json' => true]))->toBe(0);
    $page = Page::query()->where('name', 'Synthetic title')->firstOrFail();
    $translation = Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->firstOrFail();
    expect(data_get($translation->meta, 'slug'))->toBe('synthetic-url')
        ->and($translation->getAttribute('created_by'))->toBe($actor->id)->and($translation->getAttribute('updated_by'))->toBe($actor->id);
    $translation->forceFill(['content' => 'Edited'])->save();
    expect(PageUrl::query()->where('pageable_type', $page->getMorphClass())->where('pageable_id', $page->id)->count())->toBe(1)
        ->and(PageUrl::query()->where('pageable_type', $page->getMorphClass())->where('pageable_id', $page->id)->value('url'))->toBe('/synthetic-url');
});

it('keeps the day a published page went live, and never hides one behind a date still to come', function (): void {
    // Bug caught: every page and post of the old site was dated the day of the import.
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN created_at TEXT');
    $source->table('pages')->insert([
        ['id' => 71, 'title' => 'Old page', 'body' => 'A', 'status' => 'ACTIVE', 'created_at' => '2019-03-14 09:30:00'],
        ['id' => 72, 'title' => 'Zero date', 'body' => 'B', 'status' => 'ACTIVE', 'created_at' => '0000-00-00 00:00:00'],
        ['id' => 73, 'title' => 'Future date', 'body' => 'C', 'status' => 'ACTIVE', 'created_at' => now()->addYear()->toDateTimeString()],
        ['id' => 74, 'title' => 'Old draft', 'body' => 'D', 'status' => 'INACTIVE', 'created_at' => '2019-03-14 09:30:00'],
    ]);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--publish-from-source-status' => true, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $page = static fn (string $name): Page => Page::query()->where('name', $name)->firstOrFail();
    expect($page('Old page')->visible_from?->toDateString())->toBe('2019-03-14')
        ->and($page('Zero date')->visible_from?->isToday())->toBeTrue()
        ->and($page('Future date')->visible_from?->isToday())->toBeTrue()
        ->and(PublishSentinel::isDraftValue($page('Old draft')->visible_from))->toBeTrue();
});

it('leaves public pages alone where changes wait for approval, and brings new ones unpublished', function (): void {
    // Bug caught: a second import changed, or took down, pages that visitors read, without the approval the site asks for.
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->statement('ALTER TABLE pages ADD COLUMN deleted_at TEXT');
    $source->table('pages')->insert([
        ['id' => 61, 'title' => 'Opening hours', 'body' => '<p>Old words</p>', 'status' => 'PUBLISHED', 'slug' => 'opening-hours', 'deleted_at' => null],
        ['id' => 62, 'title' => 'Prices', 'body' => '<p>Cheap</p>', 'status' => 'PUBLISHED', 'slug' => 'prices', 'deleted_at' => null],
    ]);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--publish-from-source-status' => true, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);

    app()->instance(PageImportDestination::class, new class implements PageImportDestination
    {
        public function keepsImportsApart(): bool
        {
            return true;
        }

        public function describe(ImportSession $session, int $pages): ?ImportDestinationData
        {
            return null;
        }
    });
    // Only the address changes for the first page, so its own row counts as unchanged.
    $source->table('pages')->where('id', 61)->update(['slug' => 'hours']);
    $source->table('pages')->where('id', 62)->update(['deleted_at' => '2026-01-01 00:00:00']);
    $source->table('pages')->insert(['id' => 63, 'title' => 'New page', 'body' => 'New', 'status' => 'PUBLISHED', 'slug' => 'new-page', 'deleted_at' => null]);

    expect(Artisan::call('voyager-importer:import', $options))->toBe(0, Artisan::output());

    $addresses = PageUrl::query()->where('site_id', $site->id)->where('status', true)->pluck('url')->all();
    expect($addresses)->toContain('/opening-hours', '/prices')
        ->and($addresses)->not->toContain('/hours')
        ->and(Page::query()->where('name', 'Prices')->exists())->toBeTrue()
        ->and(PublishSentinel::isDraftValue(Page::query()->where('name', 'Prices')->firstOrFail()->visible_from))->toBeFalse()
        ->and(PublishSentinel::isDraftValue(Page::query()->where('name', 'New page')->firstOrFail()->visible_from))->toBeTrue()
        ->and(data_get(ImportSession::query()->latest('id')->firstOrFail()->result_summary, 'warnings'))->toContain(__('capell-voyager-importer::commands.waits_for_approval'));
});

it('preserves Voyager publication states and soft deletion', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN deleted_at TEXT');
    $source->table('pages')->insert([
        ['id' => 51, 'title' => 'Published fixture', 'body' => 'A', 'status' => 'PUBLISHED', 'deleted_at' => null],
        ['id' => 52, 'title' => 'Inactive fixture', 'body' => 'B', 'status' => 'INACTIVE', 'deleted_at' => null],
        ['id' => 53, 'title' => 'Deleted fixture', 'body' => 'C', 'status' => 'ACTIVE', 'deleted_at' => '2022-01-01 00:00:00'],
    ]);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--publish-from-source-status' => true, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.pages.created'))->toBe(3);
    $published = Page::query()->where('name', 'Published fixture')->firstOrFail();
    $inactive = Page::query()->where('name', 'Inactive fixture')->firstOrFail();
    $deleted = Page::withTrashed()->where('name', 'Deleted fixture')->firstOrFail();
    expect(PublishSentinel::isDraftValue($published->visible_from))->toBeFalse()
        ->and(PublishSentinel::isDraftValue($inactive->visible_from))->toBeTrue()
        ->and($deleted->trashed())->toBeTrue();
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.pages.skipped'))->toBe(3);
});

it('keeps words that were changed here, says so, and still brings the other pages', function (): void {
    // Bug caught: one corrected sentence in Capell stopped every later run of the import.
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 54, 'title' => 'Conflict fixture', 'body' => 'Original', 'status' => 'DRAFT']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $translation = Translation::query()->where('title', 'Conflict fixture')->firstOrFail();
    $translation->forceFill(['content' => 'Local edit'])->save();
    $source->table('pages')->where('id', 54)->update(['body' => 'Source edit']);
    $source->table('pages')->insert(['id' => 60, 'title' => 'Written since', 'body' => 'New', 'status' => 'DRAFT']);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(json_encode(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'unmapped_fields'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->toContain('pages:54:text')
        ->and($translation->refresh()->content)->toBe('Local edit')
        ->and(Page::query()->where('name', 'Written since')->exists())->toBeTrue();
});

it('refuses a mixed global and site import until their source identities are separated', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 55, 'title' => 'Mixed fixture', 'body' => 'Content', 'status' => 'DRAFT']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'settings,pages', '--site-id' => (string) $site->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(1)
        ->and(Page::query()->where('name', 'Mixed fixture')->exists())->toBeFalse()
        ->and(SettingsProperty::query()->where('group', 'admin')->where('name', 'google_oauth_token')->exists())->toBeFalse();
});

it('refuses page images until their media can be imported', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN image TEXT');
    $source->table('pages')->insert(['id' => 56, 'title' => 'Image fixture', 'body' => 'Content', 'status' => 'DRAFT', 'image' => 'pages/image.png']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(1)
        ->and(Page::query()->where('name', 'Image fixture')->exists())->toBeFalse();
});

it('refuses populated custom page fields until contributors can preserve them', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN hero TEXT');
    $source->table('pages')->insert(['id' => 57, 'title' => 'Custom fixture', 'body' => 'Content', 'status' => 'DRAFT', 'hero' => 'Synthetic hero']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(1)
        ->and(Page::query()->where('name', 'Custom fixture')->exists())->toBeFalse();
});

it('imports contributor-mapped page columns through the page source key', function (): void {
    $this->app->tag([FakeVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    Schema::table('pages', static function (Illuminate\Database\Schema\Blueprint $table): void {
        $table->string('hero')->nullable();
    });
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN hero TEXT');
    $source->table('pages')->insert(['id' => 58, 'title' => 'Contributed page', 'body' => 'Content', 'status' => 'DRAFT', 'hero' => 'Synthetic hero']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $page = Page::query()->where('name', 'Contributed page')->firstOrFail();
    expect($page->getAttribute('hero'))->toBe('Synthetic hero');
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.pages.skipped'))->toBe(1);
});

it('records explicitly skipped unmapped page fields without printing their values', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN hero TEXT');
    $source->statement('ALTER TABLE pages ADD COLUMN image TEXT');
    $source->table('pages')->insert(['id' => 59, 'title' => 'Skipped fields', 'body' => 'Content', 'status' => 'DRAFT', 'hero' => 'synthetic-private-value', 'image' => 'images/example.png']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--skip-unmapped' => true, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $output = Artisan::output();
    expect($output)->not->toContain('synthetic-private-value');
    $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'unmapped_fields'))->toBe(['pages:59:hero', 'pages:59:image'])
        ->and(Page::query()->where('name', 'Skipped fields')->exists())->toBeTrue();
});

it('uses a contributor template mapping to select the destination layout', function (): void {
    $this->app->tag([FakeVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN template TEXT');
    $source->table('pages')->insert(['id' => 60, 'title' => 'Template page', 'body' => 'Content', 'status' => 'DRAFT', 'template' => 'page.home']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $mappedLayout = Layout::factory()->create(['site_id' => $site->id, 'key' => 'home', 'default' => false]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    expect(Page::query()->where('name', 'Template page')->firstOrFail()->layout_id)->toBe($mappedLayout->id);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.pages.skipped'))->toBe(1);
});

it('keeps the existing publication time when an imported published page changes', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 77, 'title' => 'First', 'body' => 'Content', 'status' => 'PUBLISHED']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--publish-from-source-status' => true, '--json' => true];
    try {
        Date::setTestNow('2026-01-01 12:00:00');
        expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
        $page = Page::query()->where('name', 'First')->firstOrFail();
        $published = $page->visible_from?->toDateTimeString();
        if ($published === null) {
            throw new LogicException('The imported page was not published.');
        }

        $source->table('pages')->where('id', 77)->update(['title' => 'Second']);
        Date::setTestNow('2026-02-01 12:00:00');
        expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
            ->and($page->refresh()->visible_from?->toDateTimeString())->toBe($published);
    } finally {
        Date::setTestNow();
    }
});

it('does not create an active public URL for a soft-deleted page', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->statement('ALTER TABLE pages ADD COLUMN deleted_at TEXT');
    $source->table('pages')->insert(['id' => 78, 'title' => 'Deleted', 'body' => 'Content', 'status' => 'PUBLISHED', 'slug' => 'deleted-fixture', 'deleted_at' => '2020-01-01 00:00:00']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--publish-from-source-status' => true, '--json' => true]))->toBe(0);
    $page = Page::query()->withTrashed()->where('name', 'Deleted')->firstOrFail();
    expect(PageUrl::query()->where('pageable_type', $page->getMorphClass())->where('pageable_id', $page->id)->where('status', true)->exists())->toBeFalse();
});

it('deactivates an imported page URL when the source page is later soft deleted', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->statement('ALTER TABLE pages ADD COLUMN deleted_at TEXT');
    $source->table('pages')->insert(['id' => 79, 'title' => 'Some other title', 'body' => 'Content', 'status' => 'PUBLISHED', 'slug' => 'later-deleted']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id, '--publish-from-source-status' => true, '--json' => true];
    $first = Artisan::call('voyager-importer:import', $options);
    expect($first)->toBe(0);
    $source->table('pages')->where('id', 79)->update(['deleted_at' => '2020-01-01 00:00:00']);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(PageUrl::query()->where('url', '/later-deleted')->where('status', true)->exists())->toBeFalse();
    $page = Page::query()->withTrashed()->where('name', 'Some other title')->firstOrFail();
    expect(PageUrl::query()->where('pageable_type', $page->getMorphClass())->where('pageable_id', $page->id)->where('status', true)->pluck('url')->all())->toBe([]);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $session = ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid($output))->firstOrFail();
    $result = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);
    expect($result->skipped)->toBe([])
        ->and(PageUrl::query()->where('url', '/later-deleted')->where('status', true)->exists())->toBeTrue();
});

it('refuses a source row with legacy alias-based provenance instead of duplicating it', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 102, 'title' => 'Legacy fixture', 'body' => 'Content', 'status' => 'DRAFT']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    DB::table('import_source_keys')->insert([
        'site_scope' => 'site:' . $site->id, 'source_environment' => 'voyager-db', 'entity_type' => 'page',
        'source_key_hash' => hash('sha256', 'voyager_fixture:102'), 'target_class' => Page::class,
        'target_id' => '1', 'source_checksum' => str_repeat('a', 64), 'target_checksum' => str_repeat('b', 64),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(1)
        ->and(Page::query()->where('name', 'Legacy fixture')->exists())->toBeFalse();
});

it('does not bin a page whose words were changed here', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN deleted_at TEXT');
    $source->table('pages')->insert(['id' => 54, 'title' => 'Conflict fixture', 'body' => 'Original', 'status' => 'PUBLISHED']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--publish-from-source-status' => true, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    Translation::query()->where('title', 'Conflict fixture')->firstOrFail()->forceFill(['content' => 'Local edit'])->save();
    $source->table('pages')->where('id', 54)->update(['deleted_at' => '2024-01-01 00:00:00']);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    expect(Page::query()->withTrashed()->where('name', 'Conflict fixture')->sole()->trashed())->toBeFalse();
});
