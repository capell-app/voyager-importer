<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Exceptions\DatabaseImportFailureException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Actions\ImportVoyagerPageUrlAction;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Spatie\Permission\Models\Role;

uses(UsesIsolatedMigrationDatabase::class);

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function reviewFiveOptions(array $extra = []): array
{
    return ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'review-five', '--json' => true, ...$extra];
}

/** @return list<string> */
function reviewFiveSeedUsers(int $count): array
{
    $source = VoyagerFixture::load('1.8.0');
    $source->table('roles')->insert([['id' => 1, 'name' => 'review-five-editor'], ['id' => 2, 'name' => 'review-five-author']]);
    $rows = [];
    for ($id = 1; $id <= $count; $id++) {
        $rows[] = ['id' => $id, 'name' => 'User ' . $id, 'email' => 'user-' . $id . '@example.test', 'password' => 'synthetic', 'role_id' => $id % 2 === 0 ? 2 : 1];
    }
    foreach (array_chunk($rows, 50) as $chunk) {
        $source->table('users')->insert($chunk);
    }

    return array_column($rows, 'email');
}

/** @return list<string> the SQL run while $callback executes */
function reviewFiveQueries(Closure $callback): array
{
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $callback();

    return $queries;
}

it('reports a failed row import without row values or a previous exception chain', function (): void {
    User::factory()->create(['name' => 'synthetic-secret-name', 'email' => 'existing-unique@example.test']);
    DB::statement('CREATE UNIQUE INDEX synthetic_users_name_unique ON users(name)');
    VoyagerFixture::load('1.8.0')->table('users')->insert(['id' => 7, 'name' => 'synthetic-secret-name', 'email' => 'fixture-secret@example.test', 'password' => 'synthetic-hash-value']);
    $fake = Exceptions::fake();

    expect(Artisan::call('voyager-importer:import', reviewFiveOptions(['--only' => 'users'])))->toBe(1);

    $reported = $fake->reported();
    expect($reported)->not->toBe([]);
    foreach ($reported as $exception) {
        $text = $exception::class . $exception->getMessage() . $exception->getTraceAsString();
        expect($exception->getPrevious())->toBeNull()
            ->and($text)->not->toContain('synthetic-secret-name')->not->toContain('fixture-secret@example.test')->not->toContain('synthetic-hash-value');
    }
    $failure = collect($reported)->first(static fn (Throwable $exception): bool => $exception instanceof DatabaseImportFailureException);
    expect($failure)->toBeInstanceOf(DatabaseImportFailureException::class)
        ->and($failure?->getMessage())->toContain('session ' . ImportSession::query()->latest('id')->firstOrFail()->id, 'users source key 7', 'UniqueConstraintViolationException');
});

it('assigns roles in bulk with a bounded number of role queries and a correct result', function (): void {
    reviewFiveSeedUsers(200);

    $queries = reviewFiveQueries(function (): void {
        expect(Artisan::call('voyager-importer:import', reviewFiveOptions(['--only' => 'users,roles'])))->toBe(0);
    });

    $roleQueries = array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'model_has_roles'));
    expect(count($roleQueries))->toBeLessThan(10)
        ->and(User::query()->whereHas('roles', static fn ($query) => $query->where('name', 'review-five-editor'))->count())->toBe(100)
        ->and(User::query()->whereHas('roles', static fn ($query) => $query->where('name', 'review-five-author'))->count())->toBe(100);
});

it('assigns roles to users an earlier session imported when only roles are selected, in bounded queries', function (): void {
    reviewFiveSeedUsers(200);
    expect(Artisan::call('voyager-importer:import', reviewFiveOptions(['--only' => 'users'])))->toBe(0);
    expect(DB::table('model_has_roles')->count())->toBe(0);

    $queries = reviewFiveQueries(function (): void {
        expect(Artisan::call('voyager-importer:import', reviewFiveOptions(['--only' => 'roles'])))->toBe(0);
    });

    // The run costs about 125 queries whether 20 or 200 users are involved; a per-user cost would exceed 400.
    expect(count($queries))->toBeLessThan(160)
        ->and(User::query()->where('email', 'user-1@example.test')->firstOrFail()->hasRole('review-five-editor'))->toBeTrue()
        ->and(User::query()->where('email', 'user-2@example.test')->firstOrFail()->hasRole('review-five-author'))->toBeTrue()
        ->and(DB::table('model_has_roles')->count())->toBe(200);
    // Re-running assigns nothing new and does not duplicate pivot rows.
    expect(Artisan::call('voyager-importer:import', reviewFiveOptions(['--only' => 'roles'])))->toBe(0)
        ->and(DB::table('model_has_roles')->count())->toBe(200);
});

it('reports a role for a user that was never imported instead of assigning it', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('roles')->insert(['id' => 1, 'name' => 'review-five-editor']);
    $source->table('users')->insert(['id' => 5, 'name' => 'Never imported', 'email' => 'never@example.test', 'password' => 'synthetic', 'role_id' => 1]);

    expect(Artisan::call('voyager-importer:import', reviewFiveOptions(['--only' => 'roles'])))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect(data_get($result, 'unmapped_fields'))->toContain('users:5:role_id (user not imported)')
        ->and(User::query()->where('email', 'never@example.test')->exists())->toBeFalse()
        ->and(Role::query()->where('name', 'review-five-editor')->exists())->toBeTrue();
});

it('treats a destination URL that differs only in case as taken', function (): void {
    $site = Site::factory()->for(Language::factory()->default())->create();
    $language = Language::factory()->create(['code' => 'fr']);
    $page = Page::factory()->create(['site_id' => $site->id]);
    $existing = PageUrl::factory()->create(['site_id' => $site->id, 'language_id' => $language->id, 'url' => '/about', 'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->id]);

    expect(ImportVoyagerPageUrlAction::urlTaken($site->id, $language->id, '/About'))->toBeTrue()
        ->and(ImportVoyagerPageUrlAction::urlTaken($site->id, $language->id, '/ABOUT'))->toBeTrue()
        ->and(ImportVoyagerPageUrlAction::urlTaken($site->id, $language->id, '/about', $existing->getKey()))->toBeFalse()
        ->and(ImportVoyagerPageUrlAction::urlTaken($site->id, $language->id, '/contact'))->toBeFalse()
        ->and(ImportVoyagerPageUrlAction::urlTaken($site->id + 1, $language->id, '/About'))->toBeFalse();
});

function reviewFiveSite(): Site
{
    $site = Site::factory()->for(Language::factory()->default())->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);

    return $site;
}

/** @return array{0: Site, 1: Connection} */
function reviewFiveSitePages(): array
{
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN slug TEXT');
    $source->statement('ALTER TABLE pages ADD COLUMN author_id INTEGER');

    return [reviewFiveSite(), $source];
}

it('imports a page with an author id, reporting it as unmapped rather than refusing the row', function (): void {
    [$site, $source] = reviewFiveSitePages();
    $source->table('pages')->insert(['id' => 1, 'title' => 'Authored', 'slug' => 'authored', 'status' => 'ACTIVE', 'body' => '<p>Hi</p>', 'author_id' => 99]);

    expect(Artisan::call('voyager-importer:import', reviewFiveOptions(['--only' => 'pages', '--site-id' => (string) $site->id])))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect(data_get($result, 'entities.pages.created'))->toBe(1)
        ->and(data_get($result, 'unmapped_fields'))->toContain('pages:1:author_id')
        ->and(Page::query()->where('site_id', $site->id)->where('name', 'Authored')->exists())->toBeTrue();
});

it('lists destination URL collisions in the preview, case-insensitively, including the home page', function (): void {
    [$site, $source] = reviewFiveSitePages();
    $source->table('pages')->insert([
        ['id' => 1, 'title' => 'Home', 'slug' => '/', 'status' => 'ACTIVE', 'body' => 'x'],
        ['id' => 2, 'title' => 'About', 'slug' => 'About', 'status' => 'ACTIVE', 'body' => 'x'],
        ['id' => 3, 'title' => 'Fresh', 'slug' => 'fresh', 'status' => 'ACTIVE', 'body' => 'x'],
    ]);
    $existing = Page::factory()->create(['site_id' => $site->id]);
    foreach (['/', '/about'] as $url) {
        PageUrl::factory()->create(['site_id' => $site->id, 'language_id' => $site->language_id, 'url' => $url, 'pageable_type' => $existing->getMorphClass(), 'pageable_id' => $existing->id]);
    }

    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0);
    $conflicts = data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'url_conflicts');

    expect($conflicts)->toBe([
        ['entity' => 'pages', 'source_id' => '1', 'url' => '/', 'home' => true],
        ['entity' => 'pages', 'source_id' => '2', 'url' => '/About', 'home' => false],
    ]);
});

it('refuses before any write when a destination URL is taken and --url-conflict is fail', function (): void {
    [$site, $source] = reviewFiveSitePages();
    $source->table('pages')->insert([
        ['id' => 1, 'title' => 'Fresh', 'slug' => 'fresh', 'status' => 'ACTIVE', 'body' => 'x'],
        ['id' => 2, 'title' => 'About', 'slug' => 'About', 'status' => 'ACTIVE', 'body' => 'x'],
    ]);
    $existing = Page::factory()->create(['site_id' => $site->id]);
    PageUrl::factory()->create(['site_id' => $site->id, 'language_id' => $site->language_id, 'url' => '/about', 'pageable_type' => $existing->getMorphClass(), 'pageable_id' => $existing->id]);
    $pagesBefore = Page::query()->count();

    expect(Artisan::call('voyager-importer:import', reviewFiveOptions(['--only' => 'pages', '--site-id' => (string) $site->id])))->toBe(1)
        ->and(Artisan::output())->toContain('Nothing was written', 'pages 2 (/About)', '--url-conflict=skip')
        ->and(Page::query()->count())->toBe($pagesBefore);
});

it('imports without claiming a taken URL when --url-conflict is skip, and reports the home page', function (): void {
    [$site, $source] = reviewFiveSitePages();
    $source->table('pages')->insert([
        ['id' => 1, 'title' => 'Home', 'slug' => '/', 'status' => 'ACTIVE', 'body' => 'x'],
        ['id' => 2, 'title' => 'About', 'slug' => 'About', 'status' => 'ACTIVE', 'body' => 'x'],
        ['id' => 3, 'title' => 'Fresh', 'slug' => 'fresh', 'status' => 'ACTIVE', 'body' => 'x'],
    ]);
    $existing = Page::factory()->create(['site_id' => $site->id]);
    foreach (['/', '/about'] as $url) {
        PageUrl::factory()->create(['site_id' => $site->id, 'language_id' => $site->language_id, 'url' => $url, 'pageable_type' => $existing->getMorphClass(), 'pageable_id' => $existing->id]);
    }
    $options = reviewFiveOptions(['--only' => 'pages', '--site-id' => (string) $site->id, '--url-conflict' => 'skip']);

    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect(data_get($result, 'entities.pages.created'))->toBe(3)
        ->and(data_get($result, 'unmapped_fields'))->toContain('pages:1:url / skipped (home page: map manually)', 'pages:2:url /About skipped (destination URL exists)')
        ->and(PageUrl::query()->where('url', '/fresh')->count())->toBe(1)
        ->and(PageUrl::query()->whereIn('url', ['/', '/about', '/About'])->count())->toBe(2)
        ->and(Page::query()->where('name', 'Home')->exists())->toBeTrue();
    // A re-run is idempotent: the page it already imported does not count as a conflict with itself.
    expect(Artisan::call('voyager-importer:import', reviewFiveOptions(['--only' => 'pages', '--site-id' => (string) $site->id])))->toBe(1);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
});

it('rejects an unknown --url-conflict value', function (): void {
    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--url-conflict' => 'overwrite']))->toBe(1);
});
