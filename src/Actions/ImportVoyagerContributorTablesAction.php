<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\VoyagerImporter\Data\VoyagerImportCounts;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Capell\VoyagerImporter\Data\VoyagerPageImportResult;
use Capell\VoyagerImporter\Exceptions\DuplicateContributorIdentityException;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Support\VoyagerSourceKeyResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class ImportVoyagerContributorTablesAction
{
    public function handle(ImportSession $session, DatabaseSourceManifest $source, VoyagerImportOptions $options): VoyagerPageImportResult
    {
        $counts = new VoyagerImportCounts;
        $changes = [];
        $unmapped = [];
        $db = DB::connection($source->connection);
        $resolver = new VoyagerSourceKeyResolver($session, $source);
        foreach (resolve(VoyagerContributorRegistry::class)->tableImports() as $definition) {
            if (! in_array($definition->sourceTable, $source->tables, true)) {
                continue;
            }
            if ($definition->siteScoped !== ($session->target_type === 'site') || ($definition->siteScoped && $options->siteId === null)) {
                throw new ImportRefusedException('Contributed source table scope does not match the session.');
            }
            $class = $definition->targetClass;
            if (! is_subclass_of($class, Model::class)) {
                throw new ImportRefusedException('Contributed target is not an Eloquent model.');
            }
            $targets = config('migration-assistant.rollback_targets');
            if (! is_array($targets) || ! in_array($class, $targets, true)) {
                throw new ImportRefusedException('Contributed target is not registered for rollback.');
            }
            $target = new $class;
            $columns = $db->getSchemaBuilder()->getColumnListing($definition->sourceTable);
            foreach ($definition->identityColumns as $identityColumn) {
                if (! in_array($identityColumn, $columns, true)) {
                    throw new ImportRefusedException('Contributed source identity is unavailable.');
                }
            }
            if ($db->table($definition->sourceTable)->select($definition->identityColumns)
                ->groupBy($definition->identityColumns)->havingRaw('COUNT(*) > 1')->exists()) {
                throw new DuplicateContributorIdentityException('Contributor row identities must be unique.');
            }
            if (count(array_unique(array_values($definition->fields))) !== count($definition->fields) || array_diff(array_keys($definition->converters), array_keys($definition->fields)) !== []) {
                throw new ImportRefusedException('Contributed field mappings are ambiguous.');
            }
            foreach ($definition->fields as $sourceField => $destination) {
                if (! in_array($sourceField, $columns, true) || resolve(MapVoyagerColumnsAction::class)->isProtected($destination)
                    || ! $target->isFillable($destination) || ! $target->getConnection()->getSchemaBuilder()->hasColumn($target->getTable(), $destination)) {
                    throw new ImportRefusedException('A contributed destination field is unavailable or protected.');
                }
            }
            foreach ($db->table($definition->sourceTable)->orderBy($definition->identityColumns[0])->cursor() as $item) {
                $row = (array) $item;
                $identity = [];
                foreach ($definition->identityColumns as $column) {
                    $value = $row[$column] ?? null;
                    if (! is_string($value) && ! is_int($value)) {
                        throw new ImportRefusedException('A contributed row identity is invalid.');
                    }
                    $identity[] = $value;
                }
                $attributes = [];
                foreach ($definition->fields as $column => $destination) {
                    $value = $row[$column] ?? null;
                    if (isset($definition->converters[$column])) {
                        $value = ($definition->converters[$column])($value, $resolver);
                    }
                    if ($value !== null && ! is_scalar($value)) {
                        throw new ImportRefusedException('A contributed field has an invalid value.');
                    }
                    $attributes[$destination] = $value;
                }
                if ($definition->siteScoped) {
                    $attributes['site_id'] = $options->siteId;
                }
                foreach ($row as $field => $value) {
                    if (! in_array($field, $definition->identityColumns, true) && ! array_key_exists($field, $definition->fields) && $value !== null && $value !== '') {
                        $firstIdentity = $identity[0];
                        $safeIdentity = count($identity) === 1 && ctype_digit((string) $firstIdentity) ? (string) $firstIdentity : 'row';
                        $unmapped[] = $definition->sourceTable . ':' . $safeIdentity . ':' . $field;
                    }
                }
                $key = $source->sourceKey(json_encode([$definition->sourceTable, $identity], JSON_THROW_ON_ERROR));
                $result = resolve(SourceKeyImporter::class)->import(
                    $session,
                    'table:' . $definition->sourceTable,
                    $key,
                    $attributes,
                    $class,
                    static function (Model $model) use ($attributes): Model {
                        $model->forceFill($attributes)->save();

                        return $model;
                    },
                );
                $counts->record($result->outcome);
                if (in_array($result->outcome, ['created', 'updated'], true)) {
                    $model = $class::query()->withoutGlobalScopes()->whereKey($result->targetId)->firstOrFail();
                    $changes[] = new DatabaseRollbackChange($model, $result->beforeImage, $result);
                }
            }
        }

        return new VoyagerPageImportResult($counts->toArray(), $changes, $unmapped);
    }
}
