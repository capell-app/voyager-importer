<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Actions\DiscoverVoyagerMediaAction;
use Capell\VoyagerImporter\Actions\PreviewVoyagerAction;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Illuminate\Support\Facades\Artisan;

it('counts entities in dependency order', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $counts = app(PreviewVoyagerAction::class)->handle($db);
    expect(array_keys($counts))->toBe(PreviewVoyagerAction::ENTITIES)
        ->and($counts['settings'])->toBe(1)->and($counts['menus'])->toBe(0);
});

it('previews selected entities and validates command options', function (): void {
    VoyagerFixture::load('1.8.0');
    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--json' => true, '--only' => 'pages,settings']))->toBe(0);
    expect(array_keys((array) data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'planned')))->toBe(['settings', 'pages']);
    foreach ([['--only' => 'unknown'], ['--site-id' => '0'], ['--actor-id' => 'invalid'], ['--locale-map' => 'invalid']] as $options) {
        expect(Artisan::call('voyager-importer:import', $options))->toBe(1);
    }
    expect(Artisan::call('voyager-importer:import', ['--execute' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('Invalid value for --connection.');
});

it('counts distinct page and post media references and source redirects', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->statement('ALTER TABLE pages ADD COLUMN image TEXT');
    $db->statement('ALTER TABLE posts ADD COLUMN image TEXT');
    $db->statement('CREATE TABLE page_media (id INTEGER, page_id INTEGER, image TEXT)');
    $db->statement('CREATE TABLE redirects (id INTEGER, source TEXT, destination TEXT)');
    $db->table('pages')->insert(['id' => 1, 'image' => 'pages/hero.jpg', 'body' => '<img src="/storage/shared/photo.jpg">']);
    $db->table('posts')->insert(['id' => 1, 'image' => 'pages/hero.jpg', 'body' => '<img src="/storage/posts/cover.png">']);
    $db->table('page_media')->insert(['id' => 1, 'page_id' => 1, 'image' => 'shared/photo.jpg']);
    $db->table('redirects')->insert([['id' => 1, 'source' => '/old', 'destination' => '/new'], ['id' => 2, 'source' => '/a', 'destination' => '/b']]);
    $counts = app(PreviewVoyagerAction::class)->handle($db, ['media', 'redirects']);
    expect($counts)->toBe(['media' => 3, 'redirects' => 2]);
});

it('prints a synthetic workbench preview as JSON', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->table('pages')->insert(['id' => 1, 'title' => 'Example']);
    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'settings,pages', '--json' => true]))->toBe(0)
        ->and(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR))->toBe(['planned' => ['settings' => 1, 'pages' => 1]]);
});

it('counts unique media referenced by avatars, settings and nested JSON', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->statement('ALTER TABLE pages ADD COLUMN images TEXT');
    $db->table('users')->insert(['id' => 1, 'avatar' => 'users/avatar.png']);
    $db->table('settings')->insert(['id' => 2, 'key' => 'site.logo', 'type' => 'image', 'value' => 'branding/logo.png']);
    $db->table('pages')->insert(['id' => 1, 'images' => '[{"image":"branding/logo.png"},{"image":"gallery/photo.jpg"}]']);

    expect(app(PreviewVoyagerAction::class)->handle($db, ['media']))->toBe(['media' => 3]);
});

it('discovers unique local media paths and rejects traversal', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->statement('ALTER TABLE pages ADD COLUMN image TEXT');
    $db->table('pages')->insert(['id' => 1, 'image' => 'pages/hero.png', 'body' => '<img src="/storage/pages/hero.png">']);
    $paths = app(DiscoverVoyagerMediaAction::class)->handle($db);
    expect($paths)->toBe(['pages/hero.png']);
    $db->table('pages')->where('id', 1)->update(['image' => '../unsafe.png']);
    expect(fn () => app(DiscoverVoyagerMediaAction::class)->handle($db))->toThrow(InvalidArgumentException::class);
});
