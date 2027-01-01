<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Illuminate\Support\Facades\Artisan;

/**
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
function unmappedPreview(array $options): array
{
    expect(Artisan::call('voyager-importer:import', [...$options, '--connection' => 'voyager_fixture', '--json' => true]))->toBe(0);
    $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($decoded));

    return array_combine(array_map(strval(...), array_keys($decoded)), $decoded);
}

function unmappedSource(): void
{
    $source = VoyagerFixture::load('1.8.0');
    foreach (['headline', 'meta_keywords', 'image'] as $column) {
        $source->statement('ALTER TABLE pages ADD COLUMN ' . $column . ' TEXT');
    }
    $source->statement('ALTER TABLE posts ADD COLUMN meta_keywords TEXT');
    $source->table('pages')->insert(['id' => 1, 'title' => 'About', 'body' => '<p>About</p>', 'status' => 'ACTIVE', 'headline' => 'Short summary', 'meta_keywords' => '', 'image' => null]);
    $source->table('posts')->insert(['id' => 1, 'title' => 'Article', 'body' => '<p>Article</p>', 'status' => 'PUBLISHED', 'meta_keywords' => 'one, two']);
}

it('lists the page and post columns with content that execution would refuse', function (): void {
    unmappedSource();
    $site = Site::factory()->create();

    $result = unmappedPreview(['--only' => 'pages,posts', '--site-id' => (string) $site->id]);

    expect($result['unmapped_columns'] ?? null)->toBe(['pages.headline', 'posts.meta_keywords']);
});

it('limits the unmapped columns to the selected entities and omits them with --skip-unmapped', function (): void {
    unmappedSource();
    $site = Site::factory()->create();

    expect(unmappedPreview(['--only' => 'pages', '--site-id' => (string) $site->id])['unmapped_columns'] ?? null)->toBe(['pages.headline'])
        ->and(unmappedPreview(['--only' => 'pages,posts', '--site-id' => (string) $site->id, '--skip-unmapped' => true]))->not->toHaveKey('unmapped_columns')
        ->and(unmappedPreview(['--only' => 'settings']))->not->toHaveKey('unmapped_columns');
});

it('refuses execution on a column the preview reported and imports it with --skip-unmapped', function (): void {
    unmappedSource();
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--json' => true];

    expect(unmappedPreview(['--only' => 'pages', '--site-id' => (string) $site->id])['unmapped_columns'] ?? null)->toBe(['pages.headline'])
        ->and(Artisan::call('voyager-importer:import', $options))->toBe(1)
        ->and(Artisan::output())->toContain('"headline"');

    expect(Artisan::call('voyager-importer:import', [...$options, '--skip-unmapped' => true]))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.pages.created'))->toBe(1);
});

it('lists translation locales that have no mapping or no destination language', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 1, 'title' => 'About', 'body' => '<p>About</p>', 'status' => 'ACTIVE']);
    $source->table('translations')->insert([
        ['id' => 1, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 1, 'locale' => 'fr', 'value' => 'A propos'],
        ['id' => 2, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 1, 'locale' => 'de', 'value' => 'Uber uns'],
        ['id' => 3, 'table_name' => 'menu_items', 'column_name' => 'title', 'foreign_key' => 1, 'locale' => 'es', 'value' => 'Inicio'],
    ]);
    $site = Site::factory()->for(Language::factory()->default())->create();
    Language::factory()->create(['code' => 'fr']);

    expect(unmappedPreview(['--only' => 'translations', '--site-id' => (string) $site->id])['unmapped_locales'] ?? null)->toBe([
        ['locale' => 'de', 'language' => null, 'reason' => 'unmapped'],
        ['locale' => 'fr', 'language' => null, 'reason' => 'unmapped'],
    ])->and(unmappedPreview(['--only' => 'translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr=fr,de=de'])['unmapped_locales'] ?? null)->toBe([
        ['locale' => 'de', 'language' => 'de', 'reason' => 'missing_language'],
    ])->and(unmappedPreview(['--only' => 'pages', '--site-id' => (string) $site->id]))->not->toHaveKey('unmapped_locales');

    Language::factory()->create(['code' => 'de']);
    expect(unmappedPreview(['--only' => 'translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr=fr,de=de']))->not->toHaveKey('unmapped_locales');
});

it('says on the screen what came over and what stayed behind', function (): void {
    // Bug caught: without --json a finished import named its session only, and what was left out went unnoticed.
    unmappedSource();
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);

    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--skip-unmapped' => true]))->toBe(0);
    $output = Artisan::output();
    expect($output)->toMatch('/pages\\s*\\|\\s*1\\s*\\|/')
        ->and($output)->toContain('pages:1:headline')
        ->and($output)->not->toContain('Short summary');
});
