<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\MigrationAssistant\Actions\AssertInPlaceDatabaseIdentityAction;
use Capell\MigrationAssistant\Actions\InspectDatabaseImportWritePlanAction;
use Capell\MigrationAssistant\Actions\RegisterDatabaseSourceLabelAction;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\DatabaseImportWriteGuard;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Support\VoyagerDbImportExecutor;
use Illuminate\Support\Facades\DB;

final class RunInPlaceVoyagerSettingsAction
{
    /** @return array<string, mixed> */
    public function handle(string $logical, string $label, ?int $actorId, bool $execute, ?string $digest, ?string $sessionUuid): array
    {
        $reader = config('voyager-importer.in_place.reader_connection');
        $writer = config('voyager-importer.in_place.writer_connection');
        if (! is_string($reader) || ! is_string($writer) || $reader === '' || $writer === '' || resolve(VoyagerContributorRegistry::class)->all() !== []) {
            throw InPlaceDatabaseRefusalReason::Unsupported->exception('Distinct restricted profiles are required; in-place contributors are not implemented.');
        }
        resolve(AssertInPlaceDatabaseIdentityAction::class)->assertNames($logical, $reader, $writer);
        resolve(AssertInPlaceDatabaseIdentityAction::class)->assertEndpoints(DB::connection($logical), DB::connection($reader), DB::connection($writer));
        DatabaseImportWriteGuard::fresh($reader, $writer);
        $class = resolve(ResolveInPlaceVoyagerSettingsTargetAction::class)->handle($writer);
        $keys = ['capell.database', 'capell.roles.super_admin', 'filament-shield.super_admin.name', 'auth.defaults.guard', 'permission.models', 'settings.default_repository', 'settings.repositories', 'auth.providers.users.model', 'permission.table_names', 'permission.column_names', 'permission.teams', 'voyager-importer.in_place', 'migration-assistant.rollback_targets'];
        $plan = resolve(InspectDatabaseImportWritePlanAction::class)->handle($logical, $reader, $writer, [$class], $keys);
        $source = DatabaseSourceManifest::preview($reader, ['settings'], $label, $plan);
        if (! $execute) {
            return ['planned' => ['settings' => DB::connection($reader)->table('settings')->count()], 'write_plan' => $plan->toArray(), 'write_plan_digest' => $plan->digest()];
        }
        if ($sessionUuid === null && ($digest === null || ! hash_equals($plan->digest(), $digest))) {
            throw InPlaceDatabaseRefusalReason::Digest->exception('Execute requires the unchanged write-plan digest from preview.');
        }

        return $plan->within(function () use ($source, $plan, $label, $actorId, $sessionUuid): array {
            if ($sessionUuid === null) {
                resolve(RegisterDatabaseSourceLabelAction::class)->handle($label, $plan->readerConnection, false, false, $plan->writerConnection);
                $session = ImportSession::on($plan->writerConnection)->create(['source_environment' => 'voyager-db', 'kind' => ImportSessionKind::SiteImport, 'status' => ImportSessionStatus::Running, 'user_id' => $actorId, 'manifest' => $source->toArray(), 'resolution_map' => ['only' => ['settings']]]);
            } else {
                $session = ImportSession::on($plan->writerConnection)->where('uuid', $sessionUuid)->where('source_environment', 'voyager-db')->lockForUpdate()->firstOrFail();
                $saved = DatabaseSourceManifest::fromArray(is_array($session->manifest) ? $session->manifest : []);
                if ($saved->writePlan === null || ! hash_equals($saved->writePlan->digest(), $plan->digest()) || $saved->sourceLabel !== $label || ! in_array($session->status, [ImportSessionStatus::Validated, ImportSessionStatus::Failed], true)) {
                    throw InPlaceDatabaseRefusalReason::Unsupported->exception('The saved in-place session or physical plan changed.');
                }
                $session->forceFill(['status' => ImportSessionStatus::Running])->save();
            }
            resolve(VoyagerDbImportExecutor::class)->execute($session);

            return ['session' => $session->uuid, ...(is_array($session->result_summary) ? $session->result_summary : [])];
        });
    }
}
