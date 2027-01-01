<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\MigrationAssistant\Actions\CreateDatabaseRollbackReportAction;
use Capell\MigrationAssistant\Actions\Imports\DescribeImportDestinationAction;
use Capell\MigrationAssistant\Contracts\DatabaseImportSessionExecutor;
use Capell\MigrationAssistant\Data\DatabaseImportWritePlan;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImportActor;
use Capell\MigrationAssistant\Support\PublicRecords;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\VoyagerImporter\Actions\AssignVoyagerUserRolesAction;
use Capell\VoyagerImporter\Actions\ConvertVoyagerSettingValueAction;
use Capell\VoyagerImporter\Actions\DetectVoyagerUrlConflictsAction;
use Capell\VoyagerImporter\Actions\EnsureVoyagerUserEmailSafeAction;
use Capell\VoyagerImporter\Actions\ExecuteInPlaceVoyagerSettingsAction;
use Capell\VoyagerImporter\Actions\ImportVoyagerContributorTablesAction;
use Capell\VoyagerImporter\Actions\ImportVoyagerMediaAction;
use Capell\VoyagerImporter\Actions\ImportVoyagerMenusAction;
use Capell\VoyagerImporter\Actions\ImportVoyagerPagesAction;
use Capell\VoyagerImporter\Actions\ImportVoyagerPostsAction;
use Capell\VoyagerImporter\Actions\ImportVoyagerRedirectsAction;
use Capell\VoyagerImporter\Actions\ImportVoyagerTranslationsAction;
use Capell\VoyagerImporter\Actions\InvalidateImportedVoyagerCachesAction;
use Capell\VoyagerImporter\Actions\RecordSharedVoyagerUserReferencesAction;
use Capell\VoyagerImporter\Actions\RefuseLegacyVoyagerSourceKeysAction;
use Capell\VoyagerImporter\Actions\ResolveImportedVoyagerUsersAction;
use Capell\VoyagerImporter\Actions\ResolveInPlaceVoyagerSettingsTargetAction;
use Capell\VoyagerImporter\Actions\ResolveVoyagerLayoutTargetsAction;
use Capell\VoyagerImporter\Actions\ResolveVoyagerPackageSkipsAction;
use Capell\VoyagerImporter\Actions\ResolveVoyagerSettingKeyAction;
use Capell\VoyagerImporter\Data\VoyagerImportCounts;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Override;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Throwable;

final class VoyagerDbImportExecutor extends DatabaseImportSessionExecutor
{
    #[Override]
    public function supports(ImportSession $session): bool
    {
        return $session->source_environment === 'voyager-db';
    }

    #[Override]
    public function canRetry(ImportSession $session): bool
    {
        return false;
    }

    #[Override]
    protected function executeDatabase(ImportSession $session, DatabaseSourceManifest $source): void
    {
        if ($source->writePlan instanceof DatabaseImportWritePlan && $source->writePlan->executionMode !== 'dedicated-process') {
            resolve(ExecuteInPlaceVoyagerSettingsAction::class)->handle($session, $source);

            return;
        }

        $options = VoyagerImportOptions::fromArray($session->resolution_map);
        $importer = $session->user_id === null ? null : auth()->guard()->getProvider()?->retrieveById($session->user_id);

        // A command signs nobody in, so what this person may do on the site is asked about them by name.
        ImportActor::run($importer, fn () => $this->executeEntities($session, $source, $options), $options->siteId);
    }

    private function executeEntities(ImportSession $session, DatabaseSourceManifest $source, VoyagerImportOptions $options): void
    {
        $only = $options->only;
        if (in_array('roles', $only, true) && InstallMode::isEmbedded()) {
            throw new ImportRefusedException('Roles cannot be imported here, because this application has roles of its own. Import the other entities, then give people a role under People in Capell.');
        }

        resolve(RefuseLegacyVoyagerSourceKeysAction::class)->handle($session);
        if (array_diff($only, ['users', 'roles', 'settings', 'media', 'pages', 'posts', 'translations', 'menus', 'redirects', 'tables']) !== [] || ((array_intersect($only, ['media', 'pages', 'posts', 'translations', 'menus', 'redirects']) !== [] || (in_array('tables', $only, true) && $options->siteId !== null)) && array_intersect($only, ['users', 'roles', 'settings']) !== [])) {
            throw new ImportRefusedException('Selected entities are not yet supported for execution.');
        }

        if ($options->siteId !== null && array_intersect($only, ['pages', 'posts']) !== []) {
            $targetSite = Site::query()->find($options->siteId);
            if ($targetSite instanceof Site) {
                $missing = resolve(ResolveVoyagerLayoutTargetsAction::class)->missing($targetSite, $options, $only, CapellCore::isPackageEnabled('capell-app/blog'), $source->tables);
                if ($missing !== []) {
                    throw new ImportRefusedException((string) __('capell-voyager-importer::commands.missing_prerequisites', ['missing' => implode(', ', $missing)]));
                }
            }
        }

        if ($options->urlConflict === 'fail' && $options->siteId !== null && array_intersect($only, ['pages', 'posts', 'translations']) !== []) {
            // Refuse before any write, with the same comparison the import uses, rather than failing part-way through.
            $conflicts = resolve(DetectVoyagerUrlConflictsAction::class)->handle(DB::connection($source->connection), $options->siteId, $options->postUrlPrefix, $only, $source, $options->localeMap);
            if ($conflicts !== []) {
                throw new ImportRefusedException((string) __('capell-voyager-importer::commands.url_conflicts', ['conflicts' => VoyagerUrlConflicts::describe($conflicts)]));
            }
        }

        if (in_array('media', $only, true)) {
            VoyagerMediaWriteJournal::recoverInterrupted();
        }

        $journal = VoyagerMediaWriteJournal::durable();
        $connection = DB::connection();
        if (in_array('media', $only, true) && $connection->transactionLevel() > 0) {
            if (! method_exists($connection, 'afterRollBack')) {
                throw new ImportRefusedException('Media imports require rollback callbacks for an existing transaction.');
            }

            $connection->afterRollBack(static function () use ($journal): void {
                try {
                    $journal->rollback();
                } catch (Throwable) {
                    logger()->error('Voyager media cleanup failed after transaction rollback.', ['failed_files' => $journal->pendingCount()]);
                }
            });
        }

        try {
            DB::transaction(function () use ($session, $source, $only, $options, $journal): void {
                $entities = [];
                $changes = [];
                $sourceDb = DB::connection($source->connection);
                $users = [];
                $existingUsers = [];
                $userRoleIds = [];
                $existingRoles = [];
                $manualAssignments = [];
                $permissionTable = config('permission.table_names.role_has_permissions');
                $permissionTable = is_string($permissionTable) && $permissionTable !== '' ? $permissionTable : 'role_has_permissions';

                $roleKey = config('permission.column_names.role_pivot_key');
                $roleKey = is_string($roleKey) && $roleKey !== '' ? $roleKey : 'role_id';

                $permissionKey = config('permission.column_names.permission_pivot_key');
                $permissionKey = is_string($permissionKey) && $permissionKey !== '' ? $permissionKey : 'permission_id';

                $rolePairs = [];
                $adminMenusExcluded = 0;
                $unmappedFields = [];
                $quietUsersSaved = false;
                $sharedReferences = null;
                if (in_array('users', $only, true) && in_array('users', $source->tables, true)) {
                    if ($source->writePlan?->executionMode === 'dedicated-process') {
                        $sharedReferences = resolve(RecordSharedVoyagerUserReferencesAction::class)->handle($session, $source);
                        $counts = new VoyagerImportCounts;
                        $counts->record('skipped', count($sharedReferences->users));
                    } else {
                        $counts = new VoyagerImportCounts;
                        $userClass = config('auth.providers.users.model');
                        if (! is_string($userClass) || ! is_subclass_of($userClass, Model::class)) {
                            throw new ImportRefusedException('User model is unavailable.');
                        }

                        $userModel = new $userClass;
                        $userSchema = $userModel->getConnection()->getSchemaBuilder();
                        $hasVerifiedDate = $userSchema->hasColumn($userModel->getTable(), 'email_verified_at');
                        $hasAvatar = $userSchema->hasColumn($userModel->getTable(), 'avatar');
                        $emailIndex = VoyagerUserEmailIndex::load($userClass);
                        foreach ($sourceDb->table('users')->orderBy('id')->cursor() as $user) {
                            $row = (array) $user;
                            $id = $row['id'] ?? null;
                            try {
                                if ((! is_string($id) && ! is_int($id)) || ! ctype_digit((string) $id)) {
                                    throw new ImportRefusedException('A source user has an invalid identity.');
                                }

                                $email = $row['email'] ?? null;
                                if (! is_string($email) || $email === '') {
                                    throw new ImportRefusedException('A source user is missing an email address.');
                                }

                                $missingDefaultAvatar = ($row['avatar'] ?? null) === 'users/default.png' && ! Storage::disk('public')->exists('users/default.png');
                                if (! $hasAvatar || $missingDefaultAvatar) {
                                    if (isset($row['avatar']) && $row['avatar'] !== '') {
                                        // Capell stores no avatar on users, so the value is reported rather than written.
                                        $unmappedFields[] = 'users:' . $id . ':avatar';
                                    }
                                }

                                foreach (['settings', 'role', ...(! in_array('roles', $only, true) ? ['role_id'] : []), ...(! $hasVerifiedDate ? ['email_verified_at'] : [])] as $field) {
                                    if (isset($row[$field]) && $row[$field] !== '') {
                                        $unmappedFields[] = 'users:' . $id . ':' . $field;
                                    }
                                }

                                try {
                                    $result = resolve(SourceKeyImporter::class)->import(
                                        $session,
                                        'user',
                                        $source->sourceKey((string) $id),
                                        $row,
                                        $userClass,
                                        static function (Model $target, array $values) use ($email, $hasVerifiedDate, $hasAvatar, $missingDefaultAvatar, $emailIndex): Model {
                                            resolve(EnsureVoyagerUserEmailSafeAction::class)->handle($target, $email, $emailIndex);
                                            $attributes = array_intersect_key($values, array_flip(['name', 'email', ...($hasAvatar && ! $missingDefaultAvatar ? ['avatar'] : []), ...($hasVerifiedDate ? ['email_verified_at'] : [])]));
                                            $target->forceFill($attributes);
                                            if (isset($values['password']) && is_string($values['password'])) {
                                                $target->setRawAttributes([...$target->getAttributes(), 'password' => $values['password']]);
                                            }

                                            $target::withoutEvents(static fn () => $target->save());
                                            $emailIndex->add($email, $target->getKey());

                                            return $target;
                                        },
                                    );
                                } catch (VoyagerImportConflictException) {
                                    $counts->record('conflict');
                                    $unmappedFields[] = 'users:' . $id . ':email conflict';

                                    continue;
                                } catch (QueryException $exception) {
                                    $info = $exception->errorInfo;
                                    $driverCode = is_array($info) ? ($info[1] ?? null) : null;
                                    $sqlState = is_array($info) ? ($info[0] ?? null) : null;
                                    $isUnique = $exception instanceof UniqueConstraintViolationException || $sqlState === '23505' || in_array($driverCode, [1062, 1555, 2067, 2601, 2627], true);
                                    if (! $isUnique || ! $this->violatesEmailUniqueness($exception)) {
                                        throw $exception;
                                    }

                                    $counts->record('conflict');
                                    $unmappedFields[] = 'users:' . $id . ':email conflict';

                                    continue;
                                }

                                $counts->record($result->outcome);
                                $target = $userClass::query()->withoutGlobalScopes()->findOrFail($result->targetId);
                                if ($result->outcome !== 'conflict') {
                                    $users[(string) $id] = $target;
                                    $userRoleIds[(string) $id] = $row['role_id'] ?? null;
                                    $existingUsers[(string) $id] = $result->outcome !== 'created';
                                }

                                if (in_array($result->outcome, ['created', 'updated'], true)) {
                                    $changes[] = new DatabaseRollbackChange($target, $result->beforeImage, $result);
                                    $quietUsersSaved = true;
                                }
                            } catch (Throwable $exception) {
                                throw VoyagerSourceRowException::wrap('users', $id, $exception);
                            }
                        }
                    }

                    $entities['users'] = $counts->toArray();
                }

                $roles = [];
                if (in_array('roles', $only, true) && in_array('roles', $source->tables, true)) {
                    $counts = new VoyagerImportCounts;
                    $permissions = [];
                    $permissionCounts = new VoyagerImportCounts;
                    $permissionsByKey = [];
                    if (in_array('permissions', $source->tables, true)) {
                        foreach ($sourceDb->table('permissions')->orderBy('id')->cursor() as $permission) {
                            $row = (array) $permission;
                            try {
                                if (($row['permission_group_id'] ?? null) !== null) {
                                    throw new ImportRefusedException('Grouped Voyager permissions cannot yet be imported safely.');
                                }

                                if (! isset($row['id'], $row['key']) || (! is_int($row['id']) && ! is_string($row['id'])) || ! is_string($row['key'])) {
                                    throw new ImportRefusedException('A source permission has an invalid identity.');
                                }

                                if (isset($permissionsByKey[$row['key']])) {
                                    // Voyager has no unique constraint on permissions.key: the lowest id wins and later ids share its target.
                                    $permissions[(string) $row['id']] = $permissionsByKey[$row['key']];
                                    $permissionCounts->record('skipped');
                                    $unmappedFields[] = 'permissions:' . $row['id'] . ':skipped (duplicate source key)';

                                    continue;
                                }

                                $result = resolve(SourceKeyImporter::class)->import(
                                    $session,
                                    'permission',
                                    $source->sourceKey((string) $row['id']),
                                    $row,
                                    Permission::class,
                                    static function (Permission $target, array $values): Permission {
                                        if (! $target->exists && Permission::query()->where('name', $values['key'])->where('guard_name', 'web')->exists()) {
                                            throw new ImportRefusedException('A destination permission already exists.');
                                        }

                                        $target->forceFill(['name' => $values['key'], 'guard_name' => 'web'])->save();

                                        return $target;
                                    },
                                );
                                $target = Permission::query()->findOrFail($result->targetId);
                                $permissions[(string) $row['id']] = $target;
                                $permissionsByKey[$row['key']] = $target;
                                $permissionCounts->record($result->outcome);
                                if (in_array($result->outcome, ['created', 'updated'], true)) {
                                    $changes[] = new DatabaseRollbackChange($target, $result->beforeImage, $result);
                                }
                            } catch (Throwable $exception) {
                                throw VoyagerSourceRowException::wrap('permissions', $row['id'] ?? null, $exception);
                            }
                        }
                    }

                    foreach ($sourceDb->table('roles')->orderBy('id')->cursor() as $role) {
                        $row = (array) $role;
                        try {
                            if (! isset($row['id'], $row['name']) || (! is_int($row['id']) && ! is_string($row['id'])) || ! is_string($row['name'])) {
                                throw new ImportRefusedException('A source role has an invalid identity.');
                            }

                            $targetName = resolve(VoyagerRoleSafety::class)->target($row['name'], $options->roleMap);
                            $row['target_name'] = $targetName;
                            $result = resolve(SourceKeyImporter::class)->import(
                                $session,
                                'role',
                                $source->sourceKey((string) $row['id']),
                                $row,
                                Role::class,
                                static function (Role $target, array $values): Role {
                                    if (! $target->exists && Role::query()->where('name', $values['target_name'])->where('guard_name', 'web')->exists()) {
                                        throw new ImportRefusedException('A destination role already exists.');
                                    }

                                    $target->forceFill(['name' => $values['target_name'], 'guard_name' => 'web'])->save();

                                    return $target;
                                },
                            );
                            $counts->record($result->outcome);
                            $target = Role::query()->findOrFail($result->targetId);
                            if ($result->outcome !== 'conflict') {
                                $roles[(string) $row['id']] = $target;
                                $existingRoles[(string) $row['id']] = $result->outcome !== 'created';
                            }

                            if (in_array($result->outcome, ['created', 'updated'], true)) {
                                $changes[] = new DatabaseRollbackChange($target, $result->beforeImage, $result);
                            }
                        } catch (Throwable $exception) {
                            throw VoyagerSourceRowException::wrap('roles', $row['id'] ?? null, $exception);
                        }
                    }

                    if (in_array('permission_role', $source->tables, true)) {
                        foreach ($sourceDb->table('permission_role')->cursor() as $assignment) {
                            try {
                                $roleId = $assignment->role_id ?? null;
                                $permissionId = $assignment->permission_id ?? null;
                                if ((! is_string($roleId) && ! is_int($roleId)) || (! is_string($permissionId) && ! is_int($permissionId))) {
                                    throw new ImportRefusedException('A source permission assignment has invalid identities.');
                                }

                                $role = $roles[(string) $roleId] ?? null;
                                $permission = $permissions[(string) $permissionId] ?? null;
                                if ($role !== null && $permission !== null) {
                                    if (! $role->hasPermissionTo($permission)) {
                                        $role->givePermissionTo($permission);
                                        if ($existingRoles[(string) $roleId]) {
                                            // Outstanding while the role still holds the permission row the import added.
                                            // The target keys, not the source identities, so the rollback can recount the row.
                                            $targetRole = $role->getKey();
                                            $targetPermission = $permission->getKey();
                                            $instruction = 'Role ' . $role->name . ': permission ' . $permission->name;
                                            $manualAssignments[] = is_scalar($targetRole) && is_scalar($targetPermission)
                                                ? ['instruction' => $instruction, 'table' => $permissionTable, 'row' => [$roleKey => $targetRole, $permissionKey => $targetPermission]]
                                                : $instruction;
                                        }
                                    }
                                }
                            } catch (Throwable $exception) {
                                throw VoyagerSourceRowException::wrap('permission_role', $assignment->role_id ?? null, $exception);
                            }
                        }
                    }

                    if (! in_array('users', $only, true) && in_array('users', $source->tables, true)) {
                        // Roles without users: assign to the users an earlier session already imported from this source.
                        $userClass = config('auth.providers.users.model');
                        if (! is_string($userClass) || ! is_subclass_of($userClass, Model::class)) {
                            throw new ImportRefusedException('User model is unavailable.');
                        }

                        $resolved = resolve(ResolveImportedVoyagerUsersAction::class)->handle($session, $source, $sourceDb, $userClass);
                        $users = $resolved['users'];
                        $userRoleIds = $resolved['role_ids'];
                        $existingUsers = array_fill_keys(array_keys($users), true);
                        array_push($unmappedFields, ...$resolved['unresolved']);
                    }

                    $assigned = resolve(AssignVoyagerUserRolesAction::class)->handle($users, $roles, $userRoleIds, $existingUsers);
                    // Role assignments are journalled in the rollback report, so they are no longer manual work.
                    array_push($unmappedFields, ...$assigned['unmapped']);
                    array_push($rolePairs, ...$assigned['pairs']);
                    if (in_array('user_roles', $source->tables, true)) {
                        $pairRoleIds = [];
                        foreach ($sourceDb->table('user_roles')->cursor() as $assignment) {
                            try {
                                $userId = $assignment->user_id ?? null;
                                $roleId = $assignment->role_id ?? null;
                                if ((! is_string($userId) && ! is_int($userId)) || (! is_string($roleId) && ! is_int($roleId))) {
                                    throw new ImportRefusedException('A source role assignment has invalid identities.');
                                }

                                if (isset($users[(string) $userId], $roles[(string) $roleId])) {
                                    $pairRoleIds[(string) $userId][] = $roleId;
                                }
                            } catch (Throwable $exception) {
                                throw VoyagerSourceRowException::wrap('user_roles', $assignment->user_id ?? null, $exception);
                            }
                        }

                        $pairs = resolve(AssignVoyagerUserRolesAction::class)->handle(array_intersect_key($users, $pairRoleIds), $roles, $pairRoleIds, $existingUsers, 'user_roles');
                        array_push($rolePairs, ...$pairs['pairs']);
                    }

                    $entities['roles'] = $counts->toArray();
                    if (in_array('permissions', $source->tables, true)) {
                        $entities['permissions'] = $permissionCounts->toArray();
                    }
                }

                $counts = new VoyagerImportCounts;
                if (in_array('settings', $only, true) && in_array('settings', $source->tables, true)) {
                    $settingsClass = $source->writePlan?->executionMode === 'dedicated-process' ? resolve(ResolveInPlaceVoyagerSettingsTargetAction::class)->handle($source->writePlan->writerConnection) : SettingsProperty::class;
                    foreach (DB::connection($source->connection)->table('settings')->orderBy('id')->cursor() as $setting) {
                        $key = $setting->key ?? null;
                        $id = $setting->id ?? null;
                        try {
                            if (! is_string($key) || ! str_contains($key, '.') || (! is_string($id) && ! is_int($id))) {
                                throw new ImportRefusedException('A source setting has an invalid identity.');
                            }

                            [$group, $name] = resolve(ResolveVoyagerSettingKeyAction::class)->handle($key);
                            $value = $setting->value ?? null;
                            $type = $setting->type ?? 'text';
                            if (! is_string($type)) {
                                throw new ImportRefusedException('A source setting has an invalid type.');
                            }

                            if (in_array($type, ['image', 'file'], true) && $value !== null && $value !== '') {
                                $unmappedFields[] = 'settings:' . $id . ':value';
                            }

                            $convertedValue = resolve(ConvertVoyagerSettingValueAction::class)->handle($type, $value);
                            $row = ['group' => $group, 'name' => $name, 'value' => $convertedValue, 'type' => $type];
                            $result = resolve(SourceKeyImporter::class)->import(
                                $session,
                                'setting',
                                $source->sourceKey((string) $id),
                                $row,
                                $settingsClass,
                                static function (SettingsProperty $target, array $values): SettingsProperty {
                                    if (! $target->exists && $target->newQuery()->where('group', $values['group'])->where('name', $values['name'])->exists()) {
                                        throw new ImportRefusedException('A destination setting already exists.');
                                    }

                                    $target->forceFill([
                                        'group' => $values['group'],
                                        'name' => $values['name'],
                                        'locked' => false,
                                        'payload' => json_encode($values['value'], JSON_THROW_ON_ERROR),
                                    ])->save();

                                    return $target;
                                },
                            );
                            $counts->record($result->outcome);
                            if (in_array($result->outcome, ['created', 'updated'], true)) {
                                $target = $settingsClass::query()->findOrFail($result->targetId);
                                $changes[] = new DatabaseRollbackChange($target, $result->beforeImage, $result);
                            }
                        } catch (Throwable $exception) {
                            throw VoyagerSourceRowException::wrap('settings', $id, $exception);
                        }
                    }
                }

                if (in_array('settings', $only, true)) {
                    $entities['settings'] = $counts->toArray();
                }

                if (in_array('media', $only, true)) {
                    $media = resolve(ImportVoyagerMediaAction::class)->handle($session, $source, $options, $journal);
                    $entities['media'] = $media->counts;
                    array_push($changes, ...$media->changes);
                    array_push($unmappedFields, ...$media->skippedFields);
                }

                if (in_array('pages', $only, true)) {
                    $pages = resolve(ImportVoyagerPagesAction::class)->handle($session, $source, $options);
                    $entities['pages'] = $pages->counts;
                    array_push($unmappedFields, ...$pages->skippedFields);
                    array_push($changes, ...$pages->changes);
                }

                $packageSkips = [];
                if (in_array('posts', $only, true)) {
                    if (CapellCore::isPackageEnabled('capell-app/blog')) {
                        $posts = resolve(ImportVoyagerPostsAction::class)->handle($session, $source, $options);
                        $entities['posts'] = $posts->counts;
                        array_push($unmappedFields, ...$posts->skippedFields);
                        array_push($changes, ...$posts->changes);
                    } else {
                        $postCounts = $this->emptyCounts();
                        if (in_array('posts', $source->tables, true)) {
                            $postCounts['skipped'] = $sourceDb->table('posts')->count();
                        }

                        $entities['posts'] = $postCounts;
                        if ($postCounts['skipped'] > 0) {
                            $packageSkips['posts'] = ResolveVoyagerPackageSkipsAction::PACKAGES['posts'];
                        }
                    }
                }

                if (in_array('translations', $only, true)) {
                    $translations = resolve(ImportVoyagerTranslationsAction::class)->handle($session, $source, $options);
                    $entities['translations'] = $translations->counts;
                    array_push($changes, ...$translations->changes);
                    array_push($unmappedFields, ...$translations->skippedFields);
                }

                if (in_array('menus', $only, true)) {
                    if (in_array('menus', $source->tables, true)) {
                        $adminMenusExcluded = $sourceDb->table('menus')->where('name', 'admin')->count();
                    }

                    if (CapellCore::isPackageEnabled('capell-app/navigation')) {
                        $menus = resolve(ImportVoyagerMenusAction::class)->handle($session, $source, $options);
                        $entities['menus'] = $menus->counts;
                        array_push($changes, ...$menus->changes);
                        array_push($unmappedFields, ...$menus->skippedFields);
                    } else {
                        $menuCounts = $this->emptyCounts();
                        if (in_array('menus', $source->tables, true)) {
                            $menuCounts['skipped'] = $sourceDb->table('menus')->where('name', '!=', 'admin')->count();
                        }

                        $entities['menus'] = $menuCounts;
                        if ($menuCounts['skipped'] > 0) {
                            $packageSkips['menus'] = ResolveVoyagerPackageSkipsAction::PACKAGES['menus'];
                        }
                    }
                }

                if (in_array('redirects', $only, true)) {
                    $redirects = resolve(ImportVoyagerRedirectsAction::class)->handle($session, $source, $options);
                    $entities['redirects'] = $redirects->counts;
                    array_push($changes, ...$redirects->changes);
                }

                if (in_array('tables', $only, true)) {
                    $tables = resolve(ImportVoyagerContributorTablesAction::class)->handle($session, $source, $options);
                    $entities['tables'] = $tables->counts;
                    array_push($changes, ...$tables->changes);
                    array_push($unmappedFields, ...$tables->skippedFields);
                }

                if ($changes !== [] || $manualAssignments !== [] || $rolePairs !== []) {
                    CreateDatabaseRollbackReportAction::run($session, $changes, $rolePairs, $manualAssignments);
                }

                $warnings = resolve(ResolveVoyagerPackageSkipsAction::class)->warnings($packageSkips);
                if (DescribeImportDestinationAction::keepsImportsApart() && array_intersect(['pages', 'posts', 'translations'], $only) !== []) {
                    $warnings[] = (string) __('capell-voyager-importer::commands.waits_for_approval');
                } elseif ($options->siteId !== null && array_intersect(['pages', 'posts', 'translations'], $only) !== [] && PublicRecords::importerMayNotPublish(new Page()->forceFill(['site_id' => $options->siteId, 'blueprint_id' => Page::getDefaultType(null)?->getKey()]))) {
                    $warnings[] = (string) __('capell-voyager-importer::commands.waits_for_publisher');
                }

                $quietTranslationsSaved = false;
                foreach ($changes as $change) {
                    if ($change->model instanceof Translation) {
                        $warnings[] = (string) __('capell-voyager-importer::commands.quiet_translations');
                        $quietTranslationsSaved = true;
                        break;
                    }
                }

                if ($quietUsersSaved || $quietTranslationsSaved) {
                    $warnings[] = (string) __('capell-voyager-importer::commands.quiet_activity_log');
                }

                $session->forceFill(['status' => ImportSessionStatus::Completed, 'executed_at' => now(), 'result_summary' => ['entities' => $entities, 'changed_records' => count($changes), 'admin_menus_excluded' => $adminMenusExcluded, 'unmapped_fields' => $unmappedFields, 'warnings' => $warnings, ...($sharedReferences === null ? [] : ['shared_user_references' => ['linked' => $sharedReferences->linked, 'skipped' => $sharedReferences->skipped]])]])->save();
            });
            $journal->commitAfter($connection);
            resolve(InvalidateImportedVoyagerCachesAction::class)->handle($session);
        } catch (Throwable $throwable) {
            try {
                $journal->rollback();
            } catch (Throwable) {
                logger()->error('Voyager media cleanup failed after import failure.', ['failed_files' => $journal->pendingCount()]);
            }

            throw $throwable;
        }
    }

    /** Only a violation of the email column or its index is an email conflict; any other unique violation is a failure. */
    private function violatesEmailUniqueness(QueryException $exception): bool
    {
        $info = $exception->errorInfo;
        $message = is_array($info) && is_string($info[2] ?? null) ? $info[2] : (string) $exception->getPrevious()?->getMessage();
        // Remove echoed row values so a name or address containing "email" cannot be mistaken for the key.
        $message = (string) preg_replace(["/Duplicate entry '.*' for key/Us", '/=\(.*\)/s'], ['for key', '='], $message);

        return str_contains(strtolower($message), 'email');
    }

    /** @return array{created: int, updated: int, skipped: int, conflict: int} */
    private function emptyCounts(): array
    {
        return ['created' => 0, 'updated' => 0, 'skipped' => 0, 'conflict' => 0];
    }
}
