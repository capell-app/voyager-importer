<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\MigrationAssistant\Actions\AssertDedicatedImportProcessAction;
use Capell\MigrationAssistant\Actions\CreateDatabaseRollbackReportAction;
use Capell\MigrationAssistant\Actions\InspectDatabaseImportWritePlanAction;
use Capell\MigrationAssistant\Actions\RegisterDatabaseSourceLabelAction;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\DatabaseImportWriteGuard;
use Capell\MigrationAssistant\Support\RollbackProvenance;
use Capell\VoyagerImporter\Bridges\VoyagerHtmlCacheBridge;
use Capell\VoyagerImporter\Contracts\VoyagerDeclarativeImportContributor;
use Capell\VoyagerImporter\Data\VoyagerPlannedRecord;
use Capell\VoyagerImporter\Models\ImportedRoleAssignment;
use Capell\VoyagerImporter\Models\ImportedRolePermission;
use Capell\VoyagerImporter\Support\VoyagerDeclarativeRollbackJournal;
use Capell\VoyagerImporter\Support\VoyagerMediaWriteJournal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

final class RunDeclarativeVoyagerImportAction
{
    /**
     * @param  list<string>  $sourceTables
     * @param  list<class-string<Model>>  $targetClasses
     * @return array<string, mixed>
     */
    public function handle(VoyagerDeclarativeImportContributor $contributor, string $label, int $siteId, int $actorId, array $sourceTables, array $targetClasses, bool $execute = false, ?string $digest = null): array
    {
        $reader = config('voyager-importer.in_place.reader_connection');
        $writer = config('voyager-importer.in_place.writer_connection');
        $inspector = config('voyager-importer.in_place.inspector_connection');
        if (! is_string($reader) || ! is_string($writer) || ! is_string($inspector) || $sourceTables === [] || $targetClasses === []) {
            throw new ImportRefusedException('A declarative import requires explicit restricted profiles, sources and targets.');
        }

        $staleUrlClass = VoyagerHtmlCacheBridge::staleUrlClass();
        if ($staleUrlClass !== null) {
            // Marking the imported sites' cached URLs stale after commit is a planned write like any other.
            $targetClasses = array_values(array_unique([...$targetClasses, $staleUrlClass]));
        }

        app()->singletonIf(AssertDedicatedImportProcessAction::class);
        resolve(AssertDedicatedImportProcessAction::class)->handle($inspector, $reader, $writer);
        DatabaseImportWriteGuard::fresh($reader, $writer, dedicatedProcess: true);
        $physical = array_map(static fn (string $table): string => DB::connection($reader)->getTablePrefix() . $table, $sourceTables);
        $keys = ['capell.database', 'auth.providers.users.model', 'permission.models', 'permission.table_names', 'permission.column_names', 'permission.teams', 'voyager-importer.in_place', 'database.default', 'queue.default', 'cache.default', 'session.driver', 'filesystems', 'media-library', 'migration-assistant.limits', 'capell-html-cache', 'capell.roles.super_admin', 'filament-shield.super_admin', 'auth.defaults.guard', ...$contributor->configurationKeys()];
        $plan = resolve(InspectDatabaseImportWritePlanAction::class)->handle($inspector, $reader, $writer, $targetClasses, $keys, 'dedicated-process', $physical);
        $source = DatabaseSourceManifest::preview($reader, $sourceTables, $label, $plan);
        $sourceDigest = $this->sourceDigest($reader, $sourceTables);
        $records = $contributor->records($reader, $siteId);
        resolve(AuthoriseVoyagerPlannedRecordsAction::class)->handle($records, $siteId, $actorId);
        $recordDigest = hash('sha256', json_encode($records, JSON_THROW_ON_ERROR));
        $expectedDigest = hash('sha256', $plan->digest() . ':' . $recordDigest . ':' . $sourceDigest);
        $planned = [];
        foreach ($records as $record) {
            $plan->assertTargetClass($record->targetClass);
            $this->assertJournalled($record);
            $planned[$record->entity] = ($planned[$record->entity] ?? 0) + 1;
        }

        if (! $execute) {
            return ['planned' => $planned, 'write_plan' => $plan->toArray(), 'write_plan_digest' => $expectedDigest];
        }

        if ($digest === null || ! hash_equals($expectedDigest, $digest)) {
            throw new ImportRefusedException('Execute requires the unchanged source content and physical write-plan digest from preview.');
        }

        $recovered = VoyagerMediaWriteJournal::recoverInterrupted();
        $journal = VoyagerMediaWriteJournal::durable();
        app()->instance(VoyagerMediaWriteJournal::class, $journal);
        $sessions = [];
        try {
            $result = $plan->within(function () use ($records, $source, $sourceTables, $sourceDigest, $reader, $label, $actorId, $plan, &$sessions): array {
                $locked = $records;
                if (! hash_equals($sourceDigest, $this->sourceDigest($reader, $sourceTables))) {
                    throw new ImportRefusedException('Source content changed before the import transaction acquired its locks.');
                }

                resolve(RegisterDatabaseSourceLabelAction::class)->handle($label, $reader, false, false, $plan->writerConnection);
                foreach ($locked as $record) {
                    $scope = $record->siteId === null ? 'global' : 'site:' . $record->siteId;
                    $sessions[$scope] ??= ImportSession::query()->create(['source_environment' => 'voyager-db', 'kind' => ImportSessionKind::SiteImport, 'status' => ImportSessionStatus::Running, 'user_id' => $actorId, 'target_type' => $record->siteId === null ? null : 'site', 'target_id' => $record->siteId, 'manifest' => $source->toArray(), 'resolution_map' => ['declarative' => true]]);
                }

                $rollback = new VoyagerDeclarativeRollbackJournal;
                $counts = resolve(WriteVoyagerPlannedRecordsAction::class)->handle($source, $locked, $sessions, $rollback);
                $reports = [];
                foreach ($sessions as $scope => $session) {
                    $session->forceFill(['status' => ImportSessionStatus::Completed, 'executed_at' => now(), 'result_summary' => ['entities' => $counts, 'changed_records' => count($rollback->changes($scope)) + count($rollback->rolePairs($scope)) + count($rollback->manual($scope))]])->save();
                    $reports[$scope] = $this->rollbackReport($session, $rollback, $scope);
                }

                return [
                    'entities' => $counts,
                    'sessions' => array_map(static fn (ImportSession $session): string => $session->uuid, $sessions),
                    'rollback_reports' => array_filter($reports, static fn (?string $uuid): bool => $uuid !== null),
                    'permissions_changed' => $rollback->permissionsChanged(),
                ];
            });
            $journal->commitAfter(DB::connection($writer));
        } catch (Throwable $throwable) {
            $journal->rollback();
            throw $throwable;
        } finally {
            app()->forgetInstance(VoyagerMediaWriteJournal::class);
        }

        // Only after the commit, and outside the media rollback path: a cache failure must never undo committed work.
        $warnings = [];
        if ($result['permissions_changed'] === true) {
            resolve(PermissionRegistrar::class)->forgetCachedPermissions();
            $warnings[] = (string) __('capell-voyager-importer::commands.permission_cache_reset');
        }

        foreach ($sessions as $session) {
            resolve(InvalidateImportedVoyagerCachesAction::class)->handle($session);
        }

        return [...$result, 'warnings' => $warnings, 'recovered_media_files' => $recovered['removed']];
    }

    /** Writes the session's rollback report; changes the executor cannot restore are listed and counted as manual instructions. */
    private function rollbackReport(ImportSession $session, VoyagerDeclarativeRollbackJournal $rollback, string $scope): ?string
    {
        $changes = $rollback->changes($scope);
        $rolePairs = $rollback->rolePairs($scope);
        $manual = $rollback->manual($scope);
        if ($changes === [] && $rolePairs === [] && $manual === []) {
            return null;
        }

        return CreateDatabaseRollbackReportAction::run($session, $changes, $rolePairs, $manual)->uuid;
    }

    /**
     * Refuses, before anything is written, a record whose rows the rollback report could not journal. Without this, execute
     * writes the rows and only fails when it signs the report, after the work it cannot undo is done.
     */
    private function assertJournalled(VoyagerPlannedRecord $record): void
    {
        $journalled = match (true) {
            $record->pivot && $record->existingId === null && $record->mediaPath === null => in_array($record->targetClass, [ImportedRoleAssignment::class, ImportedRolePermission::class], true),
            $record->adoptBefore === null && $record->existingId !== null => true,
            default => RollbackProvenance::canJournalPlannedClass($record->targetClass),
        };
        if (! $journalled) {
            throw new ImportRefusedException((string) __('capell-voyager-importer::commands.unjournalled_target', ['class' => $record->targetClass]));
        }
    }

    /** @param list<string> $tables */
    private function sourceDigest(string $reader, array $tables): string
    {
        sort($tables, SORT_STRING);
        $hash = hash_init('sha256');
        foreach ($tables as $table) {
            $rows = [];
            foreach (DB::connection($reader)->table($table)->cursor() as $row) {
                $rows[] = hash('sha256', json_encode((array) $row, JSON_THROW_ON_ERROR));
            }

            sort($rows, SORT_STRING);
            hash_update($hash, $table . ':' . implode(':', $rows));
        }

        return hash_final($hash);
    }
}
