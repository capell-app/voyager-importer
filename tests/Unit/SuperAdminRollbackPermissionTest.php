<?php

declare(strict_types=1);

use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\Tests\Fixtures\Models\User;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

// Bug caught: Voyager Importer needs a rollback actor, but a fresh install's
// super_admin did not hold import-session.rollback, so the first rollback was
// refused as unauthorised until an owner granted it by hand.
it('lets a fresh install\'s super_admin roll back an import session', function (): void {
    SyncCapellPermissionsAction::run(PermissionSyncMode::Install);

    $actor = User::factory()->create();
    $actor->assignRole(Role::findByName('super_admin', 'web'));
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    expect($actor->fresh()?->checkPermissionTo(MigrationAssistantPermission::ImportSessionRollback->value))->toBeTrue();
});
