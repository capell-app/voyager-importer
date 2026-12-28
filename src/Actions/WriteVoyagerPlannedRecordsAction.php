<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Actions\StoreImportedMediaAction;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Data\SourceKeyImportResult;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\RollbackProvenance;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\VoyagerImporter\Data\VoyagerPlannedRecord;
use Capell\VoyagerImporter\Models\ImportedRoleAssignment;
use Capell\VoyagerImporter\Models\ImportedRolePermission;
use Capell\VoyagerImporter\Support\VoyagerDeclarativeRollbackJournal;
use Capell\VoyagerImporter\Support\VoyagerMediaWriteJournal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

final class WriteVoyagerPlannedRecordsAction
{
    /**
     * @param  list<VoyagerPlannedRecord>  $records
     * @param  array<string, ImportSession>  $sessions
     * @param  VoyagerDeclarativeRollbackJournal|null  $journal  receives every rollback-relevant change, per session scope
     * @return array<string, array<string, int>>
     */
    public function handle(DatabaseSourceManifest $source, array $records, array $sessions, ?VoyagerDeclarativeRollbackJournal $journal = null): array
    {
        $plan = $source->writePlan ?? throw new ImportRefusedException('A physical write plan is required for declarative imports.');
        $counts = [];
        $seen = [];
        foreach ($records as $record) {
            $plan->assertTargetClass($record->targetClass);
            $scope = $record->siteId === null ? 'global' : 'site:' . $record->siteId;
            $session = $sessions[$scope] ?? throw new ImportRefusedException('A declared record has no matching session scope.');
            $key = $source->sourceKey(VoyagerPlannedRecord::identity($record->sourceId));
            $unique = $scope . ':' . $record->entity . ':' . $key;
            if (isset($seen[$unique])) {
                throw new ImportRefusedException('Duplicate declarative source identity.');
            }

            $seen[$unique] = true;
            $attributes = $record->attributes;
            foreach ($record->references as $field => $reference) {
                $mapping = DB::connection($plan->writerConnection)->table(TableName::resolve('import_source_keys'))
                    ->where('source_environment', $session->source_environment)->where('source_identity', $source->sourceIdentity)
                    ->where('site_scope', $reference['scope'])->where('entity_type', $reference['entity'])
                    ->where('source_key_hash', hash('sha256', $source->sourceKey(VoyagerPlannedRecord::identity($reference['key']))))->first();
                if ($mapping === null || $mapping->target_class !== $reference['class']) {
                    throw new ImportRefusedException('A declared foreign-key source reference is unavailable.');
                }

                Arr::set($attributes, $field, ctype_digit((string) $mapping->target_id) ? (int) $mapping->target_id : $mapping->target_id);
            }

            $model = new $record->targetClass;
            $columns = $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());
            // A site-owned target must name its site explicitly, and only the record's own site.
            $siteOwned = $record->mediaPath === null && in_array('site_id', $columns, true);
            $wrongSite = array_key_exists('site_id', $attributes) ? $attributes['site_id'] !== $record->siteId : $siteOwned;
            if ($wrongSite || ($record->mediaPath === null && array_diff(array_keys($attributes), $columns) !== [])) {
                throw new ImportRefusedException('Declared attributes do not match the planned target schema or site.');
            }

            if ($record->adoptBefore !== null) {
                $outcome = $this->setting($source, $session, $record, $key, $attributes, $journal, $scope);
            } elseif ($record->existingId !== null) {
                $outcome = $this->reference($source, $session, $record, $key, $attributes);
            } elseif ($record->mediaPath !== null) {
                $outcome = $this->media($session, $record, $key, $attributes, $journal, $scope);
            } elseif ($record->pivot) {
                $outcome = $this->pivot($source, $session, $record, $key, $attributes, $journal, $scope);
            } else {
                $result = resolve(SourceKeyImporter::class)->import(
                    $session,
                    $record->entity,
                    $key,
                    $attributes,
                    $record->targetClass,
                    static function (Model $target) use ($attributes, $columns, $session, $plan, $record): Model {
                        if ($target instanceof Translation) {
                            $ownerClass = Relation::getMorphedModel($attributes['translatable_type']) ?? $attributes['translatable_type'];
                            $plan->assertTargetClass($ownerClass);
                            $owner = $ownerClass::query()->withoutGlobalScopes()->findOrFail($attributes['translatable_id']);
                            $ownerSite = $owner->getAttribute('site_id');
                            if (array_key_exists('site_id', $owner->getAttributes()) && ($ownerSite === null ? $record->siteId !== null : ! is_numeric($ownerSite) || (int) $ownerSite !== $record->siteId)) {
                                throw new ImportRefusedException('A translated record belongs to another site than this import.');
                            }

                            return resolve(SaveImportedVoyagerTranslationAction::class)->handle($target, $attributes, $owner, $session->user_id);
                        }

                        if ($target instanceof PageUrl) {
                            $existing = PageUrl::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('site_id', $attributes['site_id'])->where('language_id', $attributes['language_id'])->where('url', $attributes['url']);
                            if ($target->exists) {
                                $existing->whereKeyNot($target->getKey());
                            }

                            if ($existing->exists()) {
                                throw new ImportRefusedException('A destination URL already exists outside this source mapping.');
                            }
                        }

                        if (! $target->exists && $target instanceof Page) {
                            if (($attributes['parent_id'] ?? null) !== null) {
                                throw new ImportRefusedException('Declarative page hierarchy requires an explicit supported tree plan.');
                            }

                            $lastRoot = Page::query()->withoutGlobalScopes()->orderByDesc('_rgt')->lockForUpdate()->first(['_rgt']);
                            $bound = $lastRoot === null ? 0 : ($lastRoot->getRgt() ?? 0);
                            $target->forceFill(['parent_id' => null, '_lft' => $bound + 1, '_rgt' => $bound + 2]);
                        }

                        if (! $target->exists && in_array('uuid', $columns, true)) {
                            $target->setAttribute('uuid', (string) Str::uuid());
                        }

                        $target->forceFill($attributes)->save();

                        return $target;
                    },
                );
                $outcome = $result->outcome;
                $this->recordChange($journal, $scope, $record->targetClass, $result);
            }

            $counts[$record->entity] ??= ['created' => 0, 'updated' => 0, 'skipped' => 0, 'conflict' => 0, 'failed' => 0];
            $counts[$record->entity][$outcome]++;
            if ($outcome === 'conflict') {
                throw new ImportRefusedException('A destination record changed after import; no content was overwritten.');
            }
        }

        return $counts;
    }

    /** @param array<string, mixed> $attributes */
    private function setting(DatabaseSourceManifest $source, ImportSession $session, VoyagerPlannedRecord $record, string $key, array $attributes, ?VoyagerDeclarativeRollbackJournal $journal, string $scope): string
    {
        $plan = $source->writePlan ?? throw new ImportRefusedException('A physical write plan is required.');
        $class = resolve(ResolveInPlaceVoyagerSettingsTargetAction::class)->handle($plan->writerConnection);
        if ($record->targetClass !== $class || $record->existingId === null || $record->siteId !== null) {
            throw new ImportRefusedException('Only explicit migration-created settings defaults may be adopted.');
        }

        $db = DB::connection($plan->writerConnection);
        $identity = ['site_scope' => 'global', 'source_environment' => $session->source_environment, 'entity_type' => $record->entity, 'source_key_hash' => hash('sha256', $key)];
        $keys = $db->table(TableName::resolve('import_source_keys'));
        $mapping = (clone $keys)->where($identity)->lockForUpdate()->first();
        if ($mapping !== null) {
            if ((string) $mapping->target_id !== (string) $record->existingId) {
                throw new ImportRefusedException('An adopted settings identity changed.');
            }

            $result = resolve(SourceKeyImporter::class)->import(
                $session,
                $record->entity,
                $key,
                $attributes,
                $class,
                static function (Model $target) use ($attributes): Model {
                    $target->forceFill($attributes)->save();

                    return $target;
                },
            );
            $this->recordChange($journal, $scope, $class, $result);

            return $result->outcome;
        }

        $adoptBefore = $record->adoptBefore ?? throw new ImportRefusedException('An explicit settings baseline is required.');
        if (array_keys($adoptBefore) !== ['group', 'name', 'locked', 'payload']) {
            throw new ImportRefusedException('A pre-existing setting has no matching import provenance or known migration default.');
        }

        $target = $class::on($plan->writerConnection)->whereKey($record->existingId)->lockForUpdate()->firstOrFail();
        foreach ($adoptBefore as $field => $expected) {
            $actual = $field === 'locked' ? (bool) $target->getAttribute($field) : $target->getAttribute($field);
            if ($actual !== $expected) {
                throw new ImportRefusedException('A pre-existing setting differs from its migration default; it was not overwritten.');
            }
        }

        $targetId = $target->getKey();
        if (! is_int($targetId) && ! is_string($targetId)) {
            throw new ImportRefusedException('An adopted settings record requires a scalar key.');
        }

        $before = $target->getAttributes();
        $target->forceFill($attributes)->save();
        $saved = $class::on($plan->writerConnection)->whereKey($target->getKey())->firstOrFail();
        $mapping = ['target_class' => $class, 'target_id' => (string) $targetId, 'source_checksum' => $this->checksum($attributes), 'target_checksum' => $this->checksum($saved->getAttributes())];
        $mappingId = $keys->insertGetId([...$identity, 'source_identity' => $source->sourceIdentity, ...$mapping, 'created_at' => now(), 'updated_at' => now()]);
        $resolution = is_array($session->resolution_map) ? $session->resolution_map : [];
        $adopted = is_array($resolution['adopted_settings'] ?? null) ? $resolution['adopted_settings'] : [];
        $adopted[] = ['target_id' => $targetId, 'target_class' => $class, 'before_image' => $before, 'before_sha256' => $this->checksum($before)];
        $resolution['adopted_settings'] = $adopted;
        $session->forceFill(['resolution_map' => $resolution])->save();
        if (! $journal instanceof VoyagerDeclarativeRollbackJournal) {
            return 'updated';
        }

        if ($this->journallable($saved)) {
            // Journalled as an update with no earlier checksums: the rollback restores the row from its before image and
            // removes the source key this adoption created, so a re-import adopts the restored default again.
            $journal->recordChange($scope, new DatabaseRollbackChange($saved, $before, new SourceKeyImportResult('updated', $targetId, $before, ['id' => (int) $mappingId, ...$mapping, 'previous_source_checksum' => null, 'previous_target_checksum' => null])));
        } else {
            // A row written without timestamps cannot be signed into the report, so it is named for manual restoration
            // from the before image kept in the session's adopted settings, rather than failing the whole import.
            // It names no row: restoring the before image and deleting the source key cannot be read from the row alone,
            // so the step counts until the report is reviewed.
            $journal->recordManual($scope, (string) __('capell-voyager-importer::commands.rollback_manual_adopted_setting', ['class' => $class, 'id' => (string) $targetId]));
        }

        return 'updated';
    }

    /** @param array<string, mixed> $attributes */
    private function reference(DatabaseSourceManifest $source, ImportSession $session, VoyagerPlannedRecord $record, string $key, array $attributes): string
    {
        if (! in_array($record->targetClass, [config('permission.models.role'), config('permission.models.permission')], true) || $record->siteId !== null) {
            throw new ImportRefusedException('Only global generated permission and role records may be linked in place.');
        }

        $teamColumn = config('permission.column_names.team_foreign_key', 'team_id');
        if (! is_string($teamColumn) || array_diff(array_keys($attributes), ['name', 'guard_name', $teamColumn]) !== []) {
            throw new ImportRefusedException('Generated role references only accept their explicit name, guard and team identity.');
        }

        $plan = $source->writePlan ?? throw new ImportRefusedException('A physical write plan is required.');
        $db = DB::connection($plan->writerConnection);
        $model = $record->targetClass::on($plan->writerConnection)->withoutGlobalScopes()->whereKey($record->existingId)->where($attributes)->lockForUpdate()->first();
        if ($model === null) {
            throw new ImportRefusedException('A generated permission or role reference is unavailable or changed.');
        }

        $identity = ['site_scope' => 'global', 'source_environment' => $session->source_environment, 'entity_type' => $record->entity, 'source_key_hash' => hash('sha256', $key)];
        $keys = $db->table(TableName::resolve('import_source_keys'));
        $mapping = (clone $keys)->where($identity)->lockForUpdate()->first();
        $checksum = $this->checksum($attributes);
        if ($mapping !== null && ($mapping->source_identity !== $source->sourceIdentity || $mapping->target_class !== $record->targetClass || (string) $mapping->target_id !== (string) $record->existingId || ! hash_equals($mapping->source_checksum, $checksum))) {
            throw new ImportRefusedException('A generated permission or role mapping changed.');
        }

        if ($mapping === null) {
            $keys->insert([...$identity, 'source_identity' => $source->sourceIdentity, 'target_class' => $record->targetClass, 'target_id' => (string) $record->existingId, 'source_checksum' => $checksum, 'target_checksum' => $this->checksum($model->getAttributes()), 'created_at' => now(), 'updated_at' => now()]);
        }

        return $mapping === null ? 'created' : 'skipped';
    }

    /** @param array<string, mixed> $attributes */
    private function media(ImportSession $session, VoyagerPlannedRecord $record, string $key, array $attributes, ?VoyagerDeclarativeRollbackJournal $rollback, string $scope): string
    {
        $mediaPath = $record->mediaPath;
        if ($record->targetClass !== Media::class || $record->siteId === null || $mediaPath === null) {
            throw new ImportRefusedException('Imported media requires a planned Media target and site.');
        }

        $disk = Storage::disk('public');
        $root = realpath($disk->path(''));
        $path = realpath($disk->path($mediaPath));
        if (! is_string($root) || ! is_string($path) || ! str_starts_with($path, $root . DIRECTORY_SEPARATOR) || ! is_file($path)) {
            throw new ImportRefusedException('A source media file is missing or outside the local public disk.');
        }

        [$stream, $size, $hash] = $this->snapshot($path);
        try {
            if ($hash !== ($attributes['checksum'] ?? null) || $size !== ($attributes['size'] ?? null)) {
                throw new ImportRefusedException('A source media file changed since preview.');
            }

            $owner = Site::query()->findOrFail($record->siteId);
            $journal = resolve(VoyagerMediaWriteJournal::class);
            $result = resolve(SourceKeyImporter::class)->import(
                $session,
                $record->entity,
                $key,
                $attributes,
                Media::class,
                static function (Media $candidate) use ($stream, $mediaPath, $hash, $size, $owner, $journal, $attributes): Media {
                    if ($candidate->exists) {
                        throw new ImportRefusedException('Previously imported media cannot be replaced.');
                    }

                    $collection = $attributes['collection'] ?? 'default';
                    if (! is_string($collection) || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $collection) !== 1) {
                        throw new ImportRefusedException('An imported media collection is unavailable.');
                    }

                    $media = StoreImportedMediaAction::run($stream, basename($mediaPath), 'sha256-' . $hash, $size, $owner, $collection, $candidate, $journal->record(...));
                    if (isset($attributes['name']) && is_string($attributes['name'])) {
                        $media->name = $attributes['name'];
                    }

                    if (isset($attributes['custom_properties']) && is_array($attributes['custom_properties'])) {
                        $media->custom_properties = [...$media->custom_properties, ...$attributes['custom_properties']];
                    }

                    $media->save();

                    return $media;
                },
            );
            $target = Media::query()->withoutGlobalScopes()->findOrFail($result->targetId);
            if (! Storage::disk($target->disk)->exists($target->getPathRelativeToRoot())) {
                throw new ImportRefusedException('An imported media binary is unavailable.');
            }

            $this->recordChange($rollback, $scope, Media::class, $result);

            return $result->outcome;
        } finally {
            fclose($stream);
        }
    }

    /** @return array{resource, int, string} */
    private function snapshot(string $path): array
    {
        // capell-security-scan: local-stream realpath is constrained to the local public disk before snapshotting.
        $input = fopen($path, 'rb');
        $snapshot = fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($input === false || $snapshot === false) {
            if (is_resource($input)) {
                fclose($input);
            }

            if (is_resource($snapshot)) {
                fclose($snapshot);
            }

            throw new ImportRefusedException('A source media file cannot be buffered.');
        }

        $size = 0;
        $hash = hash_init('sha256');
        try {
            while (! feof($input)) {
                $chunk = fread($input, 1048576);
                if (! is_string($chunk)) {
                    throw new ImportRefusedException('A source media file cannot be read.');
                }

                $size += strlen($chunk);
                if ($size > config('migration-assistant.limits.max_media_bytes', 50 * 1024 * 1024) || fwrite($snapshot, $chunk) !== strlen($chunk)) {
                    throw new ImportRefusedException('A source media file exceeds its import limit or cannot be buffered.');
                }

                hash_update($hash, $chunk);
            }

            rewind($snapshot);
        } catch (Throwable $throwable) {
            fclose($snapshot);
            throw $throwable;
        } finally {
            fclose($input);
        }

        return [$snapshot, $size, hash_final($hash)];
    }

    /** @param array<string, mixed> $attributes */
    private function pivot(DatabaseSourceManifest $source, ImportSession $session, VoyagerPlannedRecord $record, string $key, array $attributes, ?VoyagerDeclarativeRollbackJournal $journal, string $scope): string
    {
        if (! in_array($record->targetClass, [ImportedRoleAssignment::class, ImportedRolePermission::class], true)) {
            throw new ImportRefusedException('Only declared permission pivots support composite target identities.');
        }

        $plan = $source->writePlan ?? throw new ImportRefusedException('A physical write plan is required.');
        $db = DB::connection($plan->writerConnection);
        $identity = ['site_scope' => $record->siteId === null ? 'global' : 'site:' . $record->siteId, 'source_environment' => $session->source_environment, 'entity_type' => $record->entity, 'source_key_hash' => hash('sha256', $key)];
        $keys = $db->table(TableName::resolve('import_source_keys'));
        $mapping = (clone $keys)->where($identity)->lockForUpdate()->first();
        $checksum = $this->checksum($attributes);
        $table = (new $record->targetClass)->getTable();
        if ($mapping !== null && ($mapping->source_identity !== $source->sourceIdentity || $mapping->target_class !== $record->targetClass || ! hash_equals($mapping->source_checksum, $checksum))) {
            throw new ImportRefusedException('A previously imported permission pivot changed.');
        }

        $pair = $record->targetClass === ImportedRoleAssignment::class ? $this->rolePair($attributes) : null;
        $exists = $db->table($table)->where($attributes)->exists();
        if ($mapping !== null && ! $exists) {
            throw new ImportRefusedException('A previously imported permission pivot was removed.');
        }

        if (! $exists) {
            $db->table($table)->insert($attributes);
            $journal?->markPermissionsChanged();
        }

        $mappingId = null;
        $targetId = json_encode($attributes, JSON_THROW_ON_ERROR);
        // A row that was already there, by hand or kept by a rollback, gets no source key: the import did not make it,
        // so no rollback could remove the key, and a later import would refuse once the row was removed by hand.
        if ($mapping === null && ! $exists) {
            $mappingId = $keys->insertGetId([...$identity, 'source_identity' => $source->sourceIdentity, 'target_class' => $record->targetClass, 'target_id' => $targetId, 'source_checksum' => $checksum, 'target_checksum' => $checksum, 'created_at' => now(), 'updated_at' => now()]);
        }

        if (! $exists && $journal instanceof VoyagerDeclarativeRollbackJournal) {
            if ($pair !== null) {
                // Journalled as a role pair with the source key it created; the rollback removes the key and lists the grant.
                $journal->recordRolePair($scope, [...$pair, 'mapping' => ['id' => (int) $mappingId, 'target_class' => $record->targetClass, 'target_id' => $targetId, 'source_checksum' => $checksum, 'target_checksum' => $checksum, 'previous_source_checksum' => null, 'previous_target_checksum' => null]]);
            } else {
                // Role permission rows have no rollback journal type, so each inserted row is listed for manual removal. It
                // names no row: the step also deletes the source key, which the row's absence alone does not show.
                $journal->recordManual($scope, (string) __('capell-voyager-importer::commands.rollback_manual_pivot', ['table' => $table, 'row' => $targetId]));
            }
        }

        return $exists ? 'skipped' : 'created';
    }

    /** Whether the rollback report can sign this settings row: it needs both of its timestamps. */
    private function journallable(Model $saved): bool
    {
        try {
            RollbackProvenance::entryFor($saved, 'setting');
        } catch (LogicException) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $attributes  the assignment row to insert
     * @return array{role_id: int|string, model_type: string, model_id: int|string, team_id: int|string|null}
     */
    private function rolePair(array $attributes): array
    {
        $columns = RollbackProvenance::rolePairColumns();
        $roleId = $attributes[$columns['role']] ?? null;
        $modelType = $attributes['model_type'] ?? null;
        $modelId = $attributes[$columns['model']] ?? null;
        $teamId = $columns['team'] === null ? null : ($attributes[$columns['team']] ?? null);
        // With teams on, an assignment that leaves its team out is stored under the column's default team, so the
        // rollback would look for a different row than the one the import wrote and leave that one in place.
        if ((! is_int($roleId) && ! is_string($roleId)) || ! is_string($modelType) || $modelType === '' || (! is_int($modelId) && ! is_string($modelId)) || ($teamId !== null && ! is_int($teamId) && ! is_string($teamId))
            || ($columns['team'] !== null && ! array_key_exists($columns['team'], $attributes))
            || array_diff(array_keys($attributes), array_filter([$columns['role'], 'model_type', $columns['model'], $columns['team']])) !== []) {
            throw new ImportRefusedException('A declared role assignment must name exactly its role, model type, model and team.');
        }

        return ['role_id' => $roleId, 'model_type' => $modelType, 'model_id' => $modelId, 'team_id' => $teamId];
    }

    /** @param class-string<Model> $class */
    private function recordChange(?VoyagerDeclarativeRollbackJournal $journal, string $scope, string $class, SourceKeyImportResult $result): void
    {
        if (! $journal instanceof VoyagerDeclarativeRollbackJournal || ! in_array($result->outcome, ['created', 'updated'], true)) {
            return;
        }

        $target = (new $class)->newQueryWithoutScopes()->whereKey($result->targetId)->firstOrFail();
        $journal->recordChange($scope, new DatabaseRollbackChange($target, $result->beforeImage, $result));
    }

    /** @param array<string, mixed> $attributes */
    private function checksum(array $attributes): string
    {
        $normalise = static function (mixed $value) use (&$normalise): mixed {
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value);
                }

                foreach ($value as $key => $child) {
                    $value[$key] = $normalise($child);
                }
            }

            return $value;
        };

        return hash('sha256', json_encode($normalise($attributes), JSON_THROW_ON_ERROR));
    }
}
