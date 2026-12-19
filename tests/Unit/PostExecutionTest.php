<?php

declare(strict_types=1);

use Capell\Blog\Models\Article;
use Capell\Blog\Support\BlogModelRegistrar;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Frontend\Support\Render\PublicRenderDataContributorRegistry;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerTestValues;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(UsesIsolatedMigrationDatabase::class);

it('reports skipped source posts when the optional blog package is absent', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('posts')->insert(['id' => 19, 'title' => 'Synthetic post', 'body' => 'Fixture', 'status' => 'PUBLISHED']);
    $site = Site::factory()->create();
    $preview = ['--connection' => 'voyager_fixture', '--only' => 'posts', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $preview))->toBe(0);
    $planned = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($planned, 'planned.posts'))->toBe(1)
        ->and(data_get($planned, 'skipped_without_package'))->toBe(['posts' => 'capell-app/blog']);
    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--only' => 'posts']))->toBe(0)
        ->and(Artisan::output())->toContain('capell-app/blog');
    $execute = [...$preview, '--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--site-id' => (string) $site->id];
    expect(Artisan::call('voyager-importer:import', $execute))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.posts.skipped'))->toBe(1)
        ->and(json_encode(data_get($result, 'warnings'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))->toContain('capell-app/blog');
});

it('imports and rolls back a published post when Blog is enabled', function (): void {
    CapellCore::registerPackage('capell-app/blog');
    CapellCore::getPackage('capell-app/blog')->installed = true;
    BlogModelRegistrar::register();
    app()->bind(PublicRenderDataContributorRegistry::class, static fn (): PublicRenderDataContributorRegistry => new PublicRenderDataContributorRegistry([], resolve(ExtensionContributionReceiptRegistry::class)));
    if (! Schema::hasTable('articles')) {
        (require dirname(__DIR__, 3) . '/blog/database/migrations/2026_05_10_190842_01_create_articles_table.php')->up();
    }

    $source = VoyagerFixture::load('1.8.0');
    $source->table('posts')->insert(['id' => 20, 'title' => 'Synthetic article', 'body' => '<p>Article body</p>', 'status' => 'PUBLISHED']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->create(['key' => 'article']);
    Layout::factory()->create(['site_id' => $site->id, 'key' => 'article']);
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'posts', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id, '--publish-from-source-status' => true, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($output, 'entities.posts.created'))->toBe(1);
    $session = ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid($output))->firstOrFail();
    $article = Article::query()->where('name', 'Synthetic article')->firstOrFail();
    expect(Translation::query()->where('translatable_type', $article->getMorphClass())->where('translatable_id', $article->id)->firstOrFail()->content)->toBe('<p>Article body</p>');
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.posts.skipped'))->toBe(1);
    $result = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);
    expect($result->skipped)->toBe([])->and($result->deleted)->toBe(2);
});

it('uses the supplied source post URL prefix to avoid page URL collisions', function (): void {
    CapellCore::registerPackage('capell-app/blog');
    CapellCore::getPackage('capell-app/blog')->installed = true;
    BlogModelRegistrar::register();
    app()->bind(PublicRenderDataContributorRegistry::class, static fn (): PublicRenderDataContributorRegistry => new PublicRenderDataContributorRegistry([], resolve(ExtensionContributionReceiptRegistry::class)));
    if (! Schema::hasTable('articles')) {
        (require dirname(__DIR__, 3) . '/blog/database/migrations/2026_05_10_190842_01_create_articles_table.php')->up();
    }

    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE posts ADD COLUMN slug TEXT');
    $source->table('posts')->insert(['id' => 21, 'title' => 'Synthetic post title', 'body' => 'Content', 'status' => 'DRAFT', 'slug' => 'fixture']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->create(['key' => 'article']);
    Layout::factory()->create(['site_id' => $site->id, 'key' => 'article']);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'posts', '--site-id' => (string) $site->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(1);
    expect(Artisan::call('voyager-importer:import', [...$options, '--post-url-prefix' => '/articles']))->toBe(0)
        ->and(PageUrl::query()->where('url', '/articles/fixture')->where('site_id', $site->id)->where('status', true)->exists())->toBeTrue();
});
