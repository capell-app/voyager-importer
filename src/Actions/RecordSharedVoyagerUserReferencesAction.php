<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\VoyagerImporter\Data\SharedVoyagerUserReferencesData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Records identity references only. This is deliberately not a created-target import callback. */
final class RecordSharedVoyagerUserReferencesAction
{
    public const string ENTITY = 'shared-user-reference';

    public function handle(ImportSession $session, DatabaseSourceManifest $source): SharedVoyagerUserReferencesData
    {
        $plan = $source->writePlan;
        $class = config('auth.providers.users.model');
        if ($plan === null || ! is_string($class) || ! is_subclass_of($class, Model::class)) {
            throw InPlaceDatabaseRefusalReason::Unsupported->exception('Shared-user references require an explicitly planned in-place source.');
        }
        $model = new $class;
        $physical = DB::connection($plan->readerConnection)->getTablePrefix() . $model->getTable();
        if ($model->getTable() !== 'users' || $model->getKeyName() !== 'id' || ! in_array($physical, $plan->readTables, true) || in_array($physical, [...array_values($plan->targets), ...array_values($plan->storage)], true)) {
            throw InPlaceDatabaseRefusalReason::Target->exception('Shared users must remain a protected read-only physical table.');
        }

        return $plan->within(function () use ($plan, $source, $session, $class, $physical): SharedVoyagerUserReferencesData {
            $users = [];
            $roleIds = [];
            $linked = 0;
            $skipped = 0;
            $hasRole = DB::connection($plan->readerConnection)->getSchemaBuilder()->hasColumn('users', 'role_id');
            // Only identifiers/legacy role pointers are selected: no password hash, email or mutable user fields.
            foreach (DB::connection($plan->readerConnection)->table('users')->select($hasRole ? ['id', 'role_id'] : ['id'])->orderBy('id')->cursor() as $row) {
                $id = $row->id ?? null;
                if ((! is_int($id) && ! is_string($id)) || ! ctype_digit((string) $id)) {
                    throw InPlaceDatabaseRefusalReason::Target->exception('A shared source user requires an exact numeric primary key.');
                }
                $identity = ['site_scope' => 'global', 'source_environment' => $session->source_environment, 'entity_type' => self::ENTITY, 'source_key_hash' => hash('sha256', $source->sourceKey((string) $id))];
                $checksum = hash('sha256', json_encode([$source->sourceIdentity, $physical, (string) $id], JSON_THROW_ON_ERROR));
                $existing = DB::connection($plan->writerConnection)->table(TableName::resolve('import_source_keys'))->where($identity)->lockForUpdate()->first();
                if ($existing !== null) {
                    if ($existing->source_identity !== $source->sourceIdentity || $existing->target_class !== $class || (string) $existing->target_id !== (string) $id || $existing->source_checksum !== $checksum || $existing->target_checksum !== $checksum) {
                        throw InPlaceDatabaseRefusalReason::Target->exception('Shared-user reference provenance changed.');
                    }
                    $skipped++;
                } else {
                    DB::connection($plan->writerConnection)->table(TableName::resolve('import_source_keys'))->insert([...$identity, 'source_identity' => $source->sourceIdentity, 'target_class' => $class, 'target_id' => (string) $id, 'source_checksum' => $checksum, 'target_checksum' => $checksum, 'created_at' => now(), 'updated_at' => now()]);
                    $linked++;
                }
                $reference = $class::on($plan->readerConnection)->select('id')->whereKey($id)->firstOrFail();
                $users[$id] = $reference;
                $roleIds[$id] = $hasRole ? $row->role_id : null;
            }

            return new SharedVoyagerUserReferencesData($users, $roleIds, $linked, $skipped);
        });
    }
}
