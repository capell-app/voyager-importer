<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\MigrationAssistant\Actions\CreateDatabaseRollbackReportAction;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\VoyagerImporter\Data\VoyagerImportCounts;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Support\VoyagerSourceRowException;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Throwable;

final class ExecuteInPlaceVoyagerSettingsAction
{
    public function handle(ImportSession $session, DatabaseSourceManifest $source): void
    {
        $plan = $source->writePlan;
        if ($plan === null || $session->resolution_map !== ['only' => ['settings']] || resolve(VoyagerContributorRegistry::class)->all() !== []) {
            throw InPlaceDatabaseRefusalReason::Unsupported->exception('In-place execution currently supports only built-in settings. Users and contributors are not implemented.');
        }
        $class = resolve(ResolveInPlaceVoyagerSettingsTargetAction::class)->handle($plan->writerConnection);
        $plan->assertTargetClass($class);
        $session->setConnection($plan->writerConnection);
        $counts = new VoyagerImportCounts;
        $changes = [];
        $unmapped = [];
        foreach (DB::connection($plan->readerConnection)->table('settings')->orderBy('id')->cursor() as $setting) {
            $id = $setting->id ?? null;
            try {
                $key = $setting->key ?? null;
                if ((! is_int($id) && ! is_string($id)) || ! is_string($key) || ! str_contains($key, '.') || ! is_string($setting->type ?? null)) {
                    throw InPlaceDatabaseRefusalReason::Unsupported->exception('Invalid source setting.');
                }
                [$group, $name] = explode('.', $key, 2);
                if ($group === '' || $name === '') {
                    throw InPlaceDatabaseRefusalReason::Unsupported->exception('Invalid source setting key.');
                }
                $row = ['group' => $group, 'name' => $name, 'type' => $setting->type, 'value' => resolve(ConvertVoyagerSettingValueAction::class)->handle($setting->type, $setting->value ?? null)];
                if (in_array($setting->type, ['image', 'file'], true) && ($setting->value ?? '') !== '') {
                    $unmapped[] = 'settings:' . $id . ':value';
                }
                $result = resolve(SourceKeyImporter::class)->import($session, 'setting', $source->sourceKey((string) $id), $row, $class, static function (SettingsProperty $target, array $values): SettingsProperty {
                    if (! $target->exists && $target->newQuery()->where('group', $values['group'])->where('name', $values['name'])->exists()) {
                        throw InPlaceDatabaseRefusalReason::Unsupported->exception('A destination setting already exists.');
                    }
                    $target->forceFill(['group' => $values['group'], 'name' => $values['name'], 'locked' => false, 'payload' => json_encode($values['value'], JSON_THROW_ON_ERROR)])->save();

                    return $target;
                });
                $counts->record($result->outcome);
                if (in_array($result->outcome, ['created', 'updated'], true)) {
                    $changes[] = new DatabaseRollbackChange($class::on($plan->writerConnection)->findOrFail($result->targetId), $result->beforeImage, $result);
                }
            } catch (Throwable $exception) {
                throw VoyagerSourceRowException::wrap('settings', is_int($id) || is_string($id) ? (string) $id : 'unknown', $exception);
            }
        }
        if ($changes !== []) {
            CreateDatabaseRollbackReportAction::run($session, $changes);
        }
        $session->forceFill(['status' => ImportSessionStatus::Completed, 'executed_at' => now(), 'result_summary' => ['entities' => ['settings' => $counts->toArray()], 'unmapped_fields' => $unmapped, 'warnings' => []]])->save();
    }
}
