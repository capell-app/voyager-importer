<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerTestValues;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('maps Voyager locale fields to a reversible Capell translation', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->table('pages')->insert(['id' => 62, 'title' => 'Source page', 'body' => 'Source body', 'status' => 'DRAFT']);
    $db->table('translations')->insert([
        ['id' => 1, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 62, 'locale' => 'fr_FR', 'value' => 'Titre'],
        ['id' => 2, 'table_name' => 'pages', 'column_name' => 'body', 'foreign_key' => 62, 'locale' => 'fr_FR', 'value' => 'Texte'],
    ]);
    $site = Site::factory()->for(Language::factory()->default())->create();
    $language = Language::factory()->create(['code' => 'fr']);
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages,translations', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id, '--locale-map' => 'fr_FR=fr', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($output, 'entities.translations.created'))->toBe(2);
    expect(data_get($output, 'warnings'))->toContain('Translations were saved without running host Eloquent translation listeners.');
    $session = ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid($output))->firstOrFail();
    $page = Page::query()->where('name', 'Source page')->firstOrFail();
    $translation = Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->where('language_id', $language->id)->firstOrFail();
    expect($translation->title)->toBe('Titre')->and($translation->content)->toBe('Texte');
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $rerun = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($rerun, 'entities.translations.skipped'))->toBe(2)
        ->and(data_get($rerun, 'warnings'))->toBe([]);
    $rollback = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);
    expect($rollback->skipped)->toBe([])->and($rollback->deleted)->toBe(3);
});

it('reports post translation rows as skipped when Blog is absent', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->table('translations')->insert(['id' => 4, 'table_name' => 'posts', 'column_name' => 'title', 'foreign_key' => 99, 'locale' => 'fr_FR', 'value' => 'Titre']);
    $site = Site::factory()->create();
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'translations', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.translations.skipped'))->toBe(1);
});

it('imports translated slugs and stamps translations with the selected actor', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->table('pages')->insert(['id' => 115, 'title' => 'Source', 'body' => 'Content', 'status' => 'DRAFT']);
    $db->table('translations')->insert([
        ['id' => 1, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 115, 'locale' => 'fr_FR', 'value' => 'Titre'],
        ['id' => 2, 'table_name' => 'pages', 'column_name' => 'slug', 'foreign_key' => 115, 'locale' => 'fr_FR', 'value' => 'titre-source'],
    ]);
    $site = Site::factory()->for(Language::factory()->default())->create();
    $language = Language::factory()->create(['code' => 'fr']);
    $actor = User::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages,translations', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id, '--locale-map' => 'fr_FR=fr', '--json' => true]))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $translation = Translation::query()->where('language_id', $language->id)->where('title', 'Titre')->firstOrFail();
    expect(data_get($output, 'entities.translations.created'))->toBe(2)
        ->and(data_get($translation->meta, 'slug'))->toBe('titre-source')
        ->and($translation->getAttribute('created_by'))->toBe($actor->id)->and($translation->getAttribute('updated_by'))->toBe($actor->id);
});

it('rewrites storage URLs in translated body content', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    Storage::disk('public')->put('images/test.png', VoyagerTestValues::png());
    $db = VoyagerFixture::load('1.8.0');
    $db->table('pages')->insert(['id' => 63, 'title' => 'Fixture', 'body' => '<img src="/storage/images/test.png">', 'status' => 'DRAFT']);
    $db->table('translations')->insert(['id' => 1, 'table_name' => 'pages', 'column_name' => 'body', 'foreign_key' => 63, 'locale' => 'fr_FR', 'value' => '<img src="/storage/images/test.png">']);
    $site = Site::factory()->for(Language::factory()->default())->create();
    $language = Language::factory()->create(['code' => 'fr']);
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $exit = Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media,pages,translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr_FR=fr', '--json' => true]);
    expect($exit)->toBe(0, Artisan::output());
    $page = Page::query()->where('name', 'Fixture')->firstOrFail();
    $translation = Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->where('language_id', $language->id)->firstOrFail();
    $media = Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->firstOrFail();
    expect($translation->content)->toBe('<img src="' . $media->getUrl() . '">');
});

it('brings a translated page although Voyager translated more fields than Capell has a place for', function (): void {
    // Bug caught: Voyager stores a row for every translatable field, so one search title refused all translations.
    $db = VoyagerFixture::load('1.8.0');
    $db->table('pages')->insert(['id' => 117, 'title' => 'Source', 'body' => 'Content', 'status' => 'DRAFT']);
    $db->table('translations')->insert([
        ['id' => 1, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 117, 'locale' => 'fr_FR', 'value' => 'Titre'],
        ['id' => 2, 'table_name' => 'pages', 'column_name' => 'slug', 'foreign_key' => 117, 'locale' => 'fr_FR', 'value' => ''],
        ['id' => 3, 'table_name' => 'pages', 'column_name' => 'meta_keywords', 'foreign_key' => 117, 'locale' => 'fr_FR', 'value' => ''],
        ['id' => 4, 'table_name' => 'pages', 'column_name' => 'seo_title', 'foreign_key' => 117, 'locale' => 'fr_FR', 'value' => 'synthetic-private-value'],
    ]);
    $site = Site::factory()->for(Language::factory()->default())->create();
    $language = Language::factory()->create(['code' => 'fr']);
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages,translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr_FR=fr', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(1)
        ->and(Artisan::output())->toContain('--skip-unmapped')
        ->and(Page::query()->where('name', 'Source')->exists())->toBeFalse();

    expect(Artisan::call('voyager-importer:import', [...$options, '--skip-unmapped' => true]))->toBe(0);
    $output = Artisan::output();
    expect(data_get(json_decode($output, true, flags: JSON_THROW_ON_ERROR), 'unmapped_fields'))->toContain('translations:pages:117:seo_title')
        ->and($output)->not->toContain('synthetic-private-value')
        ->and(Translation::query()->where('language_id', $language->id)->where('title', 'Titre')->exists())->toBeTrue();
});

it('counts translations for unsupported tables without exposing their values', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->table('translations')->insert([
        ['id' => 91, 'table_name' => 'menu_items', 'column_name' => 'title', 'foreign_key' => 1, 'locale' => 'fr', 'value' => 'synthetic-sensitive-value'],
        ['id' => 92, 'table_name' => 'categories', 'column_name' => 'name', 'foreign_key' => 2, 'locale' => 'fr', 'value' => 'synthetic-sensitive-value'],
    ]);
    $site = Site::factory()->create();
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'translations', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0);
    $output = Artisan::output();
    expect(data_get(json_decode($output, true, flags: JSON_THROW_ON_ERROR), 'entities.translations.skipped'))->toBe(2)
        ->and($output)->toContain('menu_items', 'categories')->not->toContain('synthetic-sensitive-value');
});

it('keeps a translation and its address that were changed here, and finishes the import', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->table('pages')->insert(['id' => 116, 'title' => 'Source', 'body' => 'Content', 'status' => 'DRAFT']);
    $db->table('translations')->insert([
        ['id' => 1, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 116, 'locale' => 'fr_FR', 'value' => 'Titre'],
        ['id' => 2, 'table_name' => 'pages', 'column_name' => 'slug', 'foreign_key' => 116, 'locale' => 'fr_FR', 'value' => 'titre'],
    ]);
    $site = Site::factory()->for(Language::factory()->default())->create();
    $language = Language::factory()->create(['code' => 'fr']);
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages,translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr_FR=fr', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $translation = Translation::query()->where('language_id', $language->id)->where('title', 'Titre')->firstOrFail();
    $translation->forceFill(['title' => 'Meilleur titre'])->saveQuietly();
    PageUrl::query()->where('language_id', $language->id)->where('url', '/titre')->firstOrFail()->forceFill(['url' => '/meilleur-titre'])->save();
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0, Artisan::output())
        ->and($translation->refresh()->title)->toBe('Meilleur titre')
        ->and(PageUrl::query()->where('language_id', $language->id)->where('url', '/meilleur-titre')->exists())->toBeTrue()
        ->and(PageUrl::query()->where('language_id', $language->id)->where('url', '/titre')->exists())->toBeFalse();
});

it('discovers media referenced only in translated content', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    Storage::disk('public')->put('images/translated.png', VoyagerTestValues::png());
    $db = VoyagerFixture::load('1.8.0');
    $db->table('pages')->insert(['id' => 94, 'title' => 'Fixture', 'body' => 'Plain content', 'status' => 'DRAFT']);
    $db->table('translations')->insert(['id' => 94, 'table_name' => 'pages', 'column_name' => 'body', 'foreign_key' => 94, 'locale' => 'fr_FR', 'value' => '<img src="/storage/images/translated.png">']);
    $site = Site::factory()->for(Language::factory()->default())->create();
    $language = Language::factory()->create(['code' => 'fr']);
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $exit = Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media,pages,translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr_FR=fr', '--json' => true]);
    expect($exit)->toBe(0, Artisan::output());
    $page = Page::query()->where('name', 'Fixture')->firstOrFail();
    $translation = Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->where('language_id', $language->id)->firstOrFail();
    $media = Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->firstOrFail();
    expect($translation->content)->toBe('<img src="' . $media->getUrl() . '">');
});

it('prints a warning when translations are saved quietly', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->table('pages')->insert(['id' => 95, 'title' => 'Warning fixture', 'body' => 'Content', 'status' => 'DRAFT']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id]))->toBe(0)
        ->and(Artisan::output())->toContain('Translations were saved without running host Eloquent translation listeners.');
});
