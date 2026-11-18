<?php

declare(strict_types=1);

use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\Tests\Fixtures\Models\User;
use Capell\VoyagerImporter\Actions\AuthoriseVoyagerPlannedRecordsAction;
use Capell\VoyagerImporter\Data\VoyagerPlannedRecord;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerOtherModel;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function voyagerSiteScopedRecord(int $siteId): VoyagerPlannedRecord
{
    return new VoyagerPlannedRecord('media', 'voyager/photo-' . $siteId . '.png', Media::class, ['name' => 'Photo'], siteId: $siteId, mediaPath: 'voyager/photo-' . $siteId . '.png');
}

function voyagerGlobalRecord(): VoyagerPlannedRecord
{
    return new VoyagerPlannedRecord('other', 1, VoyagerOtherModel::class, ['name' => 'Global']);
}

function voyagerKey(Model $model): int
{
    $key = $model->getKey();
    throw_unless(is_int($key), LogicException::class, 'Expected an integer key.');

    return $key;
}

function voyagerSiteEditor(Site $site): User
{
    config()->set('permission.teams', true);
    resolve(PermissionRegistrar::class)->teams = true;
    $editor = User::factory()->create();
    Role::findOrCreate('voyager_site_editor', 'web');
    $editor->assignRoleForSite($site, 'voyager_site_editor');
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);

    return $editor;
}

it('refuses a planned record whose site differs from the run site', function (): void {
    $run = Site::factory()->create();
    $other = Site::factory()->create();
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));

    expect(fn () => resolve(AuthoriseVoyagerPlannedRecordsAction::class)->handle([voyagerSiteScopedRecord(voyagerKey($run)), voyagerSiteScopedRecord(voyagerKey($other))], voyagerKey($run), voyagerKey($actor)))
        ->toThrow(ImportRefusedException::class, 'A planned record belongs to a different site than this import run.');
});

it('accepts site records for the run site and global records for a global actor', function (): void {
    $run = Site::factory()->create();
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));

    expect(fn () => resolve(AuthoriseVoyagerPlannedRecordsAction::class)->handle([voyagerSiteScopedRecord(voyagerKey($run)), voyagerGlobalRecord()], voyagerKey($run), voyagerKey($actor)))
        ->not->toThrow(ImportRefusedException::class);
});

it('refuses an actor that cannot reach the run site', function (): void {
    $run = Site::factory()->create();
    $assigned = Site::factory()->create();
    $actor = voyagerSiteEditor($assigned);

    expect(fn () => resolve(AuthoriseVoyagerPlannedRecordsAction::class)->handle([voyagerSiteScopedRecord(voyagerKey($run))], voyagerKey($run), voyagerKey($actor)))
        ->toThrow(ImportRefusedException::class, 'The import actor cannot manage the site this run writes to.');
});

it('lets a site-assigned actor import that site but refuses global records', function (): void {
    $run = Site::factory()->create();
    $actor = voyagerSiteEditor($run);
    $action = resolve(AuthoriseVoyagerPlannedRecordsAction::class);

    expect(fn () => $action->handle([voyagerSiteScopedRecord(voyagerKey($run))], voyagerKey($run), voyagerKey($actor)))
        ->not->toThrow(ImportRefusedException::class);

    expect(fn () => $action->handle([voyagerSiteScopedRecord(voyagerKey($run)), voyagerGlobalRecord()], voyagerKey($run), voyagerKey($actor)))
        ->toThrow(ImportRefusedException::class, 'Only an actor with access to every site can import records shared across sites.');
});

it('refuses an actor that does not exist', function (): void {
    $run = Site::factory()->create();

    expect(fn () => resolve(AuthoriseVoyagerPlannedRecordsAction::class)->handle([voyagerSiteScopedRecord(voyagerKey($run))], voyagerKey($run), 999_999))
        ->toThrow(ImportRefusedException::class, 'The import actor cannot manage the site this run writes to.');
});
