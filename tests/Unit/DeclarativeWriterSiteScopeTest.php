<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseImportWritePlan;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Actions\AuthoriseVoyagerPlannedRecordsAction;
use Capell\VoyagerImporter\Actions\WriteVoyagerPlannedRecordsAction;
use Capell\VoyagerImporter\Data\VoyagerPlannedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(UsesIsolatedMigrationDatabase::class);

/** @return array{DatabaseSourceManifest, ImportSession, int} */
function siteScopedWriterFixture(Site $site): array
{
    Schema::create('declarative_site_source', static function (Blueprint $table): void {
        $table->id();
    });
    $connection = DB::getDefaultConnection();
    $targets = [];
    foreach ([Translation::class, PageUrl::class, Page::class, Media::class] as $class) {
        $targets[$class] = DB::connection()->getTablePrefix() . (new $class)->getTable();
    }

    $plan = new DatabaseImportWritePlan($connection, $connection, $connection, ['declarative_site_source'], $targets, [], [], [], str_repeat('0', 64), 'dedicated-process');
    $source = DatabaseSourceManifest::preview($connection, ['declarative_site_source'], 'declarative-site-unit', $plan);
    $session = ImportSession::query()->create(['kind' => ImportSessionKind::SiteImport, 'source_environment' => 'voyager-db', 'target_type' => 'site', 'target_id' => $site->getKey(), 'manifest' => ['source_identity' => $source->sourceIdentity], 'resolution_map' => []]);

    return [$source, $session, siteScopedKey($site)];
}

function siteScopedKey(Model $model): int
{
    $key = $model->getKey();
    throw_unless(is_int($key), LogicException::class, 'Expected an integer key.');

    return $key;
}

it('refuses a reference resolved from another site before it can reach a foreign key', function (): void {
    $run = Site::factory()->create();
    $other = Site::factory()->create();
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));

    $record = new VoyagerPlannedRecord('page_url', 1, PageUrl::class, ['site_id' => siteScopedKey($run), 'url' => '/a'], siteId: siteScopedKey($run), references: ['pageable_id' => ['entity' => 'page', 'key' => 9, 'scope' => 'site:' . siteScopedKey($other), 'class' => Page::class]]);

    expect(fn () => resolve(AuthoriseVoyagerPlannedRecordsAction::class)->handle([$record], siteScopedKey($run), siteScopedKey($actor)))
        ->toThrow(ImportRefusedException::class, 'A planned record refers to a record imported for another site.');
});

it('allows a global reference only for an actor with access to every site', function (): void {
    $run = Site::factory()->create();
    $global = User::factory()->create();
    $global->assignRole(Role::findOrCreate('super_admin'));

    $record = new VoyagerPlannedRecord('page_url', 1, PageUrl::class, ['site_id' => siteScopedKey($run), 'url' => '/a'], siteId: siteScopedKey($run), references: ['created_by' => ['entity' => 'user', 'key' => 3, 'scope' => 'global', 'class' => User::class]]);
    $sameSite = new VoyagerPlannedRecord('page_url', 2, PageUrl::class, ['site_id' => siteScopedKey($run), 'url' => '/b'], siteId: siteScopedKey($run), references: ['pageable_id' => ['entity' => 'page', 'key' => 9, 'scope' => 'site:' . siteScopedKey($run), 'class' => Page::class]]);
    $action = resolve(AuthoriseVoyagerPlannedRecordsAction::class);

    expect(fn () => $action->handle([$record, $sameSite], siteScopedKey($run), siteScopedKey($global)))->not->toThrow(ImportRefusedException::class);

    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
    $editor = User::factory()->create();
    Role::findOrCreate('voyager_reference_editor', 'web');
    $editor->assignRoleForSite($run, 'voyager_reference_editor');
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);

    expect(fn () => $action->handle([$sameSite], siteScopedKey($run), siteScopedKey($editor)))->not->toThrow(ImportRefusedException::class)
        ->and(fn () => $action->handle([$record], siteScopedKey($run), siteScopedKey($editor)))
        ->toThrow(ImportRefusedException::class, 'Only an actor with access to every site can import records shared across sites.');
});

it('refuses a translation whose owner belongs to another site and writes nothing', function (): void {
    $run = Site::factory()->create();
    [$source, $session, $siteId] = siteScopedWriterFixture($run);
    $foreignPage = Page::factory()->create(['site_id' => Site::factory()->create()->getKey()]);
    $language = Language::query()->firstOrFail();
    $before = Translation::query()->withoutGlobalScopes()->count();
    $record = new VoyagerPlannedRecord('translation', 5, Translation::class, ['translatable_type' => $foreignPage->getMorphClass(), 'translatable_id' => $foreignPage->getKey(), 'language_id' => $language->getKey(), 'title' => 'Hijacked'], siteId: $siteId);

    expect(fn (): array => (new WriteVoyagerPlannedRecordsAction)->handle($source, [$record], ['site:' . $siteId => $session]))
        ->toThrow(ImportRefusedException::class, 'A translated record belongs to another site than this import.')
        ->and(Translation::query()->withoutGlobalScopes()->count())->toBe($before)
        ->and(DB::table(TableName::resolve('import_source_keys'))->count())->toBe(0);
});

it('refuses a site-owned record that omits or changes its site', function (): void {
    $run = Site::factory()->create();
    [$source, $session, $siteId] = siteScopedWriterFixture($run);
    $other = siteScopedKey(Site::factory()->create());
    $writer = new WriteVoyagerPlannedRecordsAction;
    $omitted = new VoyagerPlannedRecord('page_url', 1, PageUrl::class, ['url' => '/omitted'], siteId: $siteId);
    $global = new VoyagerPlannedRecord('page_url', 2, PageUrl::class, ['site_id' => $other, 'url' => '/global']);
    $media = new VoyagerPlannedRecord('media', 'voyager/a.png', Media::class, ['site_id' => $other, 'checksum' => 'x', 'size' => 1], siteId: $siteId, mediaPath: 'voyager/a.png');

    expect(fn (): array => $writer->handle($source, [$omitted], ['site:' . $siteId => $session]))->toThrow(ImportRefusedException::class, 'Declared attributes do not match the planned target schema or site.')
        ->and(fn (): array => $writer->handle($source, [$global], ['global' => $session]))->toThrow(ImportRefusedException::class, 'Declared attributes do not match the planned target schema or site.')
        ->and(fn (): array => $writer->handle($source, [$media], ['site:' . $siteId => $session]))->toThrow(ImportRefusedException::class, 'Declared attributes do not match the planned target schema or site.')
        ->and(PageUrl::query()->withoutGlobalScopes()->where('url', 'like', '/%')->whereIn('url', ['/omitted', '/global'])->count())->toBe(0)
        ->and(DB::table(TableName::resolve('import_source_keys'))->count())->toBe(0);
});
