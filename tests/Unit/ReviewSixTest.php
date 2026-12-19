<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;
use Capell\Blog\Support\BlogModelRegistrar;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Frontend\Support\Render\PublicRenderDataContributorRegistry;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Actions\ImportVoyagerPageUrlAction;
use Capell\VoyagerImporter\Actions\ResolveVoyagerLayoutTargetsAction;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

uses(UsesIsolatedMigrationDatabase::class);

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function reviewSixOptions(array $extra = []): array
{
    return ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'review-six', '--json' => true, ...$extra];
}

/** @return array<string, mixed> */
function reviewSixResult(): array
{
    $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($decoded));

    return array_combine(array_map(strval(...), array_keys($decoded)), $decoded);
}

function reviewSixSite(): Site
{
    $site = Site::factory()->for(Language::factory()->default())->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);

    return $site;
}

function reviewSixBlog(): void
{
    CapellCore::registerPackage('capell-app/blog');
    CapellCore::getPackage('capell-app/blog')->installed = true;
    BlogModelRegistrar::register();
    app()->bind(PublicRenderDataContributorRegistry::class, static fn () => new PublicRenderDataContributorRegistry([], resolve(ExtensionContributionReceiptRegistry::class)));
    if (! Schema::hasTable('articles')) {
        (require dirname(__DIR__, 3) . '/blog/database/migrations/2026_05_10_190842_01_create_articles_table.php')->up();
    }
}

it('creates pages with the layout and blueprint named by the options', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 1, 'title' => 'Marketing page', 'body' => '<p>x</p>', 'status' => 'ACTIVE']);
    $site = reviewSixSite();
    $layout = Layout::factory()->create(['site_id' => $site->id, 'key' => 'capell-marketing-layout', 'default' => false]);
    $blueprint = Blueprint::factory()->page()->create(['key' => 'capell-marketing-page']);

    expect(Artisan::call('voyager-importer:import', reviewSixOptions(['--only' => 'pages', '--site-id' => (string) $site->id, '--page-layout' => 'capell-marketing-layout', '--page-blueprint' => 'capell-marketing-page'])))->toBe(0);

    $page = Page::query()->where('site_id', $site->id)->where('name', 'Marketing page')->firstOrFail();
    expect($page->layout_id)->toBe($layout->id)->and($page->blueprint_id)->toBe($blueprint->id);
});

it('falls back to global layouts while preferring matching layouts owned by the target site', function (): void {
    $site = Site::factory()->create();
    $other = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    $global = Layout::factory()->create(['site_id' => null, 'key' => 'article', 'default' => true]);
    Layout::factory()->create(['site_id' => $other->id, 'key' => 'foreign-only', 'default' => true]);
    $resolver = resolve(ResolveVoyagerLayoutTargetsAction::class);
    $options = VoyagerImportOptions::fromArray(['only' => ['pages', 'posts']]);
    $named = VoyagerImportOptions::fromArray(['only' => ['pages'], 'page_layout' => 'article']);

    expect($resolver->handle($site, $options, false)['layout']?->id)->toBe($global->id)
        ->and($resolver->handle($site, $named, false)['layout']?->id)->toBe($global->id)
        ->and($resolver->handle($site, $options, true)['layout']?->id)->toBe($global->id)
        ->and($resolver->handle($site, VoyagerImportOptions::fromArray(['only' => ['pages'], 'page_layout' => 'foreign-only']), false)['layout'])->toBeNull();

    $local = Layout::factory()->create(['site_id' => $site->id, 'key' => 'article', 'default' => true]);
    expect($resolver->handle($site, $options, false)['layout']?->id)->toBe($local->id)
        ->and($resolver->handle($site, $named, false)['layout']?->id)->toBe($local->id)
        ->and($resolver->handle($site, $options, true)['layout']?->id)->toBe($local->id);
});

it('preserves page meta descriptions and clears them when the source becomes empty or null', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->statement('ALTER TABLE pages ADD COLUMN meta_description TEXT');
    $source->table('pages')->insert(['id' => 1, 'title' => 'Described page', 'slug' => 'described', 'body' => '<p>Body summary.</p>', 'status' => 'ACTIVE', 'meta_description' => 'Original SEO description.']);
    $site = reviewSixSite();
    $options = reviewSixOptions(['--only' => 'pages', '--site-id' => (string) $site->id]);

    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $page = Page::query()->where('name', 'Described page')->firstOrFail();
    $translation = Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->firstOrFail();
    expect($translation->meta)->toMatchArray(['slug' => 'described', 'description' => 'Original SEO description.'])
        ->and($translation->meta_description)->toBe('Original SEO description.');

    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(reviewSixResult(), 'changed_records'))->toBe(0)
        ->and($translation->fresh()?->meta_description)->toBe('Original SEO description.');

    foreach (['', null] as $removed) {
        $source->table('pages')->where('id', 1)->update(['meta_description' => $removed]);
        expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
            ->and(data_get(reviewSixResult(), 'changed_records'))->toBeGreaterThan(0);
        $translation->refresh();
        expect($translation->meta)->toMatchArray(['slug' => 'described', 'description' => $removed])
            ->and($translation->meta_description)->toBe('Body summary.');
    }

    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(reviewSixResult(), 'changed_records'))->toBe(0);
});

it('imports a page meta title into the translation meta and clears it when the source empties it', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->statement('ALTER TABLE pages ADD COLUMN meta_title TEXT');
    $source->table('pages')->insert(['id' => 1, 'title' => 'Titled page', 'slug' => 'titled', 'body' => '<p>Body.</p>', 'status' => 'ACTIVE', 'meta_title' => 'Workshop programme and timetable for the autumn term']);
    $site = reviewSixSite();
    $options = reviewSixOptions(['--only' => 'pages', '--site-id' => (string) $site->id]);

    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $page = Page::query()->where('name', 'Titled page')->firstOrFail();
    $translation = Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->firstOrFail();
    expect($translation->title)->toBe('Titled page')
        ->and($translation->meta_title)->toBe('Workshop programme and timetable for the autumn term');

    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(reviewSixResult(), 'changed_records'))->toBe(0);

    $source->table('pages')->where('id', 1)->update(['meta_title' => null]);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and($translation->fresh()?->meta_title)->toBe('');
});

it('stores layout options in the options array only when set, and rejects bad keys', function (): void {
    expect(VoyagerImportOptions::fromArray(['only' => ['pages']])->toArray())->toBe(['only' => ['pages']])
        ->and(VoyagerImportOptions::fromArray(['only' => ['pages'], 'article_layout' => 'a-b'])->toArray())->toBe(['only' => ['pages'], 'article_layout' => 'a-b'])
        ->and(fn () => VoyagerImportOptions::fromArray(['only' => ['pages'], 'page_layout' => 'bad key!']))->toThrow(InvalidArgumentException::class);
});

it('reports a missing article layout in the preview and refuses execution before writing', function (): void {
    reviewSixBlog();
    $source = VoyagerFixture::load('1.8.0');
    $source->table('posts')->insert(['id' => 5, 'title' => 'Post', 'body' => '<p>x</p>', 'status' => 'ACTIVE']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->create(['key' => 'article']);

    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'posts', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0);
    $preview = reviewSixResult();
    expect(data_get($preview, 'missing_prerequisites'))->toHaveCount(1)
        ->and(json_encode(data_get($preview, 'missing_prerequisites.0')))->toContain('--article-layout', 'article layout');

    expect(Artisan::call('voyager-importer:import', reviewSixOptions(['--only' => 'posts', '--site-id' => (string) $site->id, '--article-layout' => 'capell-article'])))->toBe(1)
        ->and(Artisan::output())->toContain('capell-article', '--article-layout')
        ->and(Article::query()->count())->toBe(0);
});

it('sets the destination author from the imported user, and reports an unresolved author', function (): void {
    Schema::table('pages', static function ($table): void {
        $table->unsignedBigInteger('author_id')->nullable();
    });
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->statement('ALTER TABLE pages ADD COLUMN author_id INTEGER');
    $source->table('users')->insert(['id' => 7, 'name' => 'Author', 'email' => 'author-7@example.test', 'password' => 'synthetic']);
    $source->table('pages')->insert([
        ['id' => 1, 'title' => 'By seven', 'slug' => 'by-seven', 'status' => 'ACTIVE', 'body' => 'x', 'author_id' => 7],
        ['id' => 2, 'title' => 'By ghost', 'slug' => 'by-ghost', 'status' => 'ACTIVE', 'body' => 'x', 'author_id' => 99],
    ]);
    $site = reviewSixSite();

    expect(Artisan::call('voyager-importer:import', reviewSixOptions(['--only' => 'users'])))->toBe(0);
    expect(Artisan::call('voyager-importer:import', reviewSixOptions(['--only' => 'pages', '--site-id' => (string) $site->id])))->toBe(0);
    $result = reviewSixResult();

    $user = User::query()->where('email', 'author-7@example.test')->firstOrFail();
    expect(Page::query()->where('name', 'By seven')->firstOrFail()->getAttribute('author_id'))->toEqual($user->id)
        ->and(Page::query()->where('name', 'By ghost')->firstOrFail()->getAttribute('author_id'))->toBeNull()
        ->and(data_get($result, 'unmapped_fields'))->toContain('pages:2:author_id unresolved')->not->toContain('pages:1:author_id');
});

/** @return array{0: Site, 1: Language} */
function reviewSixTranslated(): array
{
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->table('pages')->insert(['id' => 1, 'title' => 'Source', 'slug' => 'source', 'status' => 'ACTIVE', 'body' => 'x']);
    $source->table('translations')->insert([
        ['id' => 1, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 1, 'locale' => 'fr_FR', 'value' => 'Titre'],
        ['id' => 2, 'table_name' => 'pages', 'column_name' => 'slug', 'foreign_key' => 1, 'locale' => 'fr_FR', 'value' => 'Titre-Source'],
    ]);
    $site = reviewSixSite();
    $language = Language::factory()->create(['code' => 'fr']);
    $existing = Page::factory()->create(['site_id' => $site->id]);
    PageUrl::factory()->create(['site_id' => $site->id, 'language_id' => $language->id, 'url' => '/titre-source', 'pageable_type' => $existing->getMorphClass(), 'pageable_id' => $existing->id]);

    return [$site, $language];
}

it('lists a translated URL conflict in the preview', function (): void {
    [$site] = reviewSixTranslated();

    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'pages,translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr_FR=fr', '--json' => true]))->toBe(0);
    expect(data_get(reviewSixResult(), 'url_conflicts'))->toBe([['entity' => 'translations', 'source_id' => 'pages:1:fr_FR', 'url' => '/Titre-Source', 'home' => false]]);
});

it('refuses a translated URL conflict before writing when --url-conflict is fail', function (): void {
    [$site] = reviewSixTranslated();
    $pages = Page::query()->count();

    expect(Artisan::call('voyager-importer:import', reviewSixOptions(['--only' => 'pages,translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr_FR=fr'])))->toBe(1)
        ->and(Artisan::output())->toContain('Nothing was written', 'translations pages:1:fr_FR')
        ->and(Page::query()->count())->toBe($pages);
});

it('imports a conflicting translation without its URL when --url-conflict is skip', function (): void {
    [$site, $language] = reviewSixTranslated();

    expect(Artisan::call('voyager-importer:import', reviewSixOptions(['--only' => 'pages,translations', '--site-id' => (string) $site->id, '--locale-map' => 'fr_FR=fr', '--url-conflict' => 'skip'])))->toBe(0);
    $result = reviewSixResult();

    expect(data_get($result, 'unmapped_fields'))->toContain('translations:pages:1:url /Titre-Source skipped (destination URL exists)')
        ->and(Translation::query()->where('language_id', $language->id)->where('title', 'Titre')->exists())->toBeTrue()
        ->and(PageUrl::query()->where('language_id', $language->id)->count())->toBe(1);
});

it('reports two source rows that claim the same URL', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->table('pages')->insert([
        ['id' => 1, 'title' => 'One', 'slug' => 'same', 'status' => 'ACTIVE', 'body' => 'x'],
        ['id' => 2, 'title' => 'Two', 'slug' => 'SAME', 'status' => 'ACTIVE', 'body' => 'x'],
    ]);
    $site = reviewSixSite();

    expect(Artisan::call('voyager-importer:import', reviewSixOptions(['--only' => 'pages', '--site-id' => (string) $site->id])))->toBe(1)
        ->and(Artisan::output())->toContain('pages 2 (/SAME, duplicate in source)')
        ->and(Page::query()->where('site_id', $site->id)->count())->toBe(0);
});

it('normalises URLs with multibyte case folding', function (): void {
    expect(ImportVoyagerPageUrlAction::normalise('/ÜBER'))->toBe('/über');
});

it('assigns every user_roles pair through the bulk action', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('roles')->insert([['id' => 1, 'name' => 'six-editor'], ['id' => 2, 'name' => 'six-writer']]);
    $source->table('users')->insert(['id' => 1, 'name' => 'U1', 'email' => 'six-1@example.test', 'password' => 'synthetic']);
    $source->table('user_roles')->insert([['user_id' => 1, 'role_id' => 1], ['user_id' => 1, 'role_id' => 2]]);

    expect(Artisan::call('voyager-importer:import', reviewSixOptions(['--only' => 'users,roles'])))->toBe(0);

    $user = User::query()->where('email', 'six-1@example.test')->firstOrFail();
    expect($user->roles()->pluck('name')->sort()->values()->all())->toBe(['six-editor', 'six-writer']);
});
