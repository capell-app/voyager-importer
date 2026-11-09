<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\VoyagerImporter\Support\VoyagerSourceRowException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * Assigns imported roles to imported users in bulk: one lookup of the existing assignments and one insert per
 * chunk, with the permission cache cleared once at the end, instead of several queries and a cache reset per user.
 */
final class AssignVoyagerUserRolesAction
{
    private const int CHUNK = 500;

    /**
     * @param  array<int|string, Model>  $users  source user id => destination user
     * @param  array<int|string, Role>  $roles  source role id => destination role
     * @param  array<int|string, mixed>  $sourceRoleIds  source user id => source role_id, or a list of source role ids
     * @param  array<int|string, bool>  $existingUsers  source user id => the destination user already existed
     * @param  string  $entity  the source entity named in a failure: `users` for a role_id column, `user_roles` for pair rows
     * @return array{manual: list<string>, unmapped: list<string>, pairs: list<array{role_id: int|string, model_type: string, model_id: int|string, team_id: int|string|null}>} pairs are the assignments this call created, for the rollback journal
     */
    public function handle(array $users, array $roles, array $sourceRoleIds, array $existingUsers, string $entity = 'users'): array
    {
        $manual = [];
        $unmapped = [];
        /** @var array<string, array<string, Role>> $wanted */
        $wanted = [];
        foreach ($users as $id => $user) {
            $id = (string) $id;
            if (! method_exists($user, 'assignRole')) {
                throw VoyagerSourceRowException::wrap($entity, $id, new ImportRefusedException('The destination user model does not support roles.'));
            }
            $roleIds = $sourceRoleIds[$id] ?? null;
            foreach (is_array($roleIds) ? $roleIds : [$roleIds] as $roleId) {
                if ((is_int($roleId) || is_string($roleId)) && isset($roles[(string) $roleId])) {
                    $wanted[$id][$this->key($roles[(string) $roleId])] = $roles[(string) $roleId];
                } elseif ($roleId !== null && $roleId !== '') {
                    $unmapped[] = 'users:' . $id . ':role_id';
                }
            }
        }
        if ($wanted === []) {
            return ['manual' => $manual, 'unmapped' => $unmapped, 'pairs' => []];
        }

        $pairs = [];
        $assigned = $this->assignedPairs($users, array_keys($wanted));
        $bulk = ! (bool) config('permission.teams') && ! (bool) config('permission.events_enabled');
        $rows = [];
        $changed = false;
        foreach ($wanted as $id => $userRoles) {
            foreach ($userRoles as $role) {
                $user = $users[$id];
                if (isset($assigned[$this->key($user) . ':' . $this->key($role)])) {
                    continue;
                }
                $changed = true;
                if ($existingUsers[$id] ?? false) {
                    $manual[] = 'User ' . $id . ': role ' . $role->name;
                }
                if (! $bulk) {
                    try {
                        if (! method_exists($user, 'assignRole')) {
                            throw new ImportRefusedException('The destination user model does not support roles.');
                        }
                        $user->assignRole($role);
                    } catch (Throwable $exception) {
                        throw VoyagerSourceRowException::wrap($entity, $id, $exception);
                    }
                    $pairs[] = $this->pair($user, $role);

                    continue;
                }
                $pairs[] = $this->pair($user, $role);
                $rows[] = ['role_id' => $this->key($role), 'model_type' => $user->getMorphClass(), 'model_id' => $this->key($user)];
            }
        }
        if ($rows !== []) {
            $table = $this->setting('permission.table_names.model_has_roles', '');
            $pivotKey = config('permission.column_names.role_pivot_key');
            $morphKey = $this->setting('permission.column_names.model_morph_key', 'model_id');
            try {
                foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                    DB::table($table)->insert(array_map(static fn (array $row): array => [
                        (is_string($pivotKey) ? $pivotKey : 'role_id') => $row['role_id'],
                        'model_type' => $row['model_type'],
                        $morphKey => $row['model_id'],
                    ], $chunk));
                }
            } catch (Throwable $exception) {
                throw VoyagerSourceRowException::wrap($entity, null, $exception);
            }
            foreach ($users as $user) {
                $user->unsetRelation('roles');
            }
        }
        if ($changed) {
            resolve(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        return ['manual' => $manual, 'unmapped' => $unmapped, 'pairs' => $pairs];
    }

    /** @return array{role_id: int|string, model_type: string, model_id: int|string, team_id: int|string|null} */
    private function pair(Model $user, Role $role): array
    {
        $userKey = $user->getKey();
        $roleKey = $role->getKey();
        if ((! is_int($userKey) && ! is_string($userKey)) || (! is_int($roleKey) && ! is_string($roleKey))) {
            throw new ImportRefusedException('A role assignment requires scalar keys.');
        }
        $teamId = null;
        if ((bool) config('permission.teams')) {
            // With teams the same role and user can be assigned once per team, so the journal must name the team or a
            // rollback could remove another team's assignment. An unknown team key means it cannot be journalled safely.
            $teamKey = config('permission.column_names.team_foreign_key');
            if (! is_string($teamKey) || $teamKey === '') {
                throw new ImportRefusedException('Role assignments cannot be journalled because the permission team key is unknown.');
            }
            $current = resolve(PermissionRegistrar::class)->getPermissionsTeamId();
            $teamId = is_int($current) || is_string($current) ? $current : null;
        }

        return ['role_id' => $roleKey, 'model_type' => $user->getMorphClass(), 'model_id' => $userKey, 'team_id' => $teamId];
    }

    /**
     * @param  array<int|string, Model>  $users
     * @param  list<string|int>  $ids
     * @return array<string, true> "userKey:roleKey" pairs that already exist
     */
    private function assignedPairs(array $users, array $ids): array
    {
        $table = $this->setting('permission.table_names.model_has_roles', '');
        $pivotKey = config('permission.column_names.role_pivot_key');
        $pivotKey = is_string($pivotKey) ? $pivotKey : 'role_id';
        $morphKey = $this->setting('permission.column_names.model_morph_key', 'model_id');
        $pairs = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $keys = array_map(fn (int|string $id): string => $this->key($users[$id]), $chunk);
            $type = $users[$chunk[0]]->getMorphClass();
            foreach (DB::table($table)->where('model_type', $type)->whereIn($morphKey, $keys)->get([$morphKey, $pivotKey]) as $row) {
                $pairs[$this->scalar(data_get($row, $morphKey)) . ':' . $this->scalar(data_get($row, $pivotKey))] = true;
            }
        }

        return $pairs;
    }

    private function setting(string $key, string $default): string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function key(Model $model): string
    {
        return $this->scalar($model->getKey());
    }

    private function scalar(mixed $value): string
    {
        return is_int($value) || is_string($value) ? (string) $value : '';
    }
}
