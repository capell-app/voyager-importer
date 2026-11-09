<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Models\ImportSession;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds the destination users that an earlier session already imported from this source, through the
 * source-key table, so roles can be assigned to them when a run selects roles without users.
 */
final class ResolveImportedVoyagerUsersAction
{
    private const int CHUNK = 500;

    /**
     * @param  class-string<Model>  $userClass
     * @return array{users: array<int|string, Model>, role_ids: array<int|string, mixed>, unresolved: list<string>}
     */
    public function handle(ImportSession $session, DatabaseSourceManifest $source, Connection $sourceDb, string $userClass): array
    {
        $hasRoleId = $sourceDb->getSchemaBuilder()->hasColumn('users', 'role_id');
        $scope = $session->target_type === 'site' ? 'site:' . $session->target_id : 'global';
        $users = [];
        $roleIds = [];
        $unresolved = [];
        $sourceDb->table('users')->select($hasRoleId ? ['id', 'role_id'] : ['id'])->chunkById(self::CHUNK, function (Collection $rows) use (&$users, &$roleIds, &$unresolved, $hasRoleId, $session, $source, $userClass, $scope): void {
            $batch = [];
            foreach ($rows as $row) {
                $id = data_get($row, 'id');
                if ((is_int($id) || is_string($id)) && ctype_digit((string) $id)) {
                    $batch[(string) $id] = $hasRoleId ? data_get($row, 'role_id') : null;
                }
            }

            $hashes = [];
            foreach (array_keys($batch) as $id) {
                $hashes[hash('sha256', $source->sourceKey((string) $id))] = (string) $id;
            }

            $targets = [];
            foreach (DB::table(TableName::resolve('import_source_keys'))
                ->where('site_scope', $scope)
                ->where('source_environment', $session->source_environment)
                ->where('entity_type', 'user')
                ->where('source_identity', $source->sourceIdentity)
                ->where('target_class', $userClass)
                ->whereIn('source_key_hash', array_keys($hashes))
                ->get(['source_key_hash', 'target_id']) as $mapping) {
                $hash = data_get($mapping, 'source_key_hash');
                $target = data_get($mapping, 'target_id');
                if (is_string($hash) && (is_int($target) || is_string($target))) {
                    $targets[(string) $target] = $hashes[$hash] ?? null;
                }
            }

            $found = [];
            if ($targets !== []) {
                foreach ($userClass::query()->withoutGlobalScopes()->whereKey(array_keys($targets))->get() as $user) {
                    $key = $user->getKey();
                    $id = is_int($key) || is_string($key) ? ($targets[(string) $key] ?? null) : null;
                    if ($id !== null) {
                        $found[$id] = true;
                        $users[$id] = $user;
                        $roleIds[$id] = $batch[$id];
                    }
                }
            }

            foreach ($batch as $id => $roleId) {
                if (! isset($found[$id]) && $roleId !== null && $roleId !== '') {
                    $unresolved[] = 'users:' . $id . ':role_id (user not imported)';
                }
            }
        }, 'id');

        return ['users' => $users, 'role_ids' => $roleIds, 'unresolved' => $unresolved];
    }
}
