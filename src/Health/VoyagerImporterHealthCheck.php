<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Health;

use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\MigrationAssistant\Contracts\ImportSessionExecutor;
use Capell\VoyagerImporter\Support\VoyagerDbImportExecutor;
use Illuminate\Support\Collection;
use Throwable;

final class VoyagerImporterHealthCheck implements ChecksExtensionHealth
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /**
     * @return Collection<int, DoctorCheckResultData>
     */
    public static function runDiagnostics(): Collection
    {
        $check = new self;

        return collect([
            $check->executorContractCheck(),
            $check->executorResolvableCheck(),
        ]);
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()
            ->every(static fn (DoctorCheckResultData $result): bool => $result->passed);
    }

    public function executorContractCheck(): DoctorCheckResultData
    {
        $implementedContracts = class_implements(VoyagerDbImportExecutor::class);
        $compatible = is_array($implementedContracts)
            && in_array(ImportSessionExecutor::class, $implementedContracts, true);

        return new DoctorCheckResultData(
            label: (string) __('capell-voyager-importer::health.contract.label'),
            passed: $compatible,
            message: $compatible
                ? (string) __('capell-voyager-importer::health.contract.passed')
                : (string) __('capell-voyager-importer::health.contract.failed'),
            remediation: $compatible
                ? null
                : (string) __('capell-voyager-importer::health.contract.remediation'),
            id: 'legacy.voyager.migration.assistant.executor.contract',
        );
    }

    public function executorResolvableCheck(): DoctorCheckResultData
    {
        $resolvable = $this->canResolveExecutor();

        return new DoctorCheckResultData(
            label: (string) __('capell-voyager-importer::health.executor.label'),
            passed: $resolvable,
            message: $resolvable
                ? (string) __('capell-voyager-importer::health.executor.passed')
                : (string) __('capell-voyager-importer::health.executor.failed'),
            remediation: $resolvable
                ? null
                : (string) __('capell-voyager-importer::health.executor.remediation'),
            id: 'legacy.voyager.database.executor',
        );
    }

    public function canResolveExecutor(): bool
    {
        try {
            return resolve(VoyagerDbImportExecutor::class) instanceof ImportSessionExecutor;
        } catch (Throwable) {
            return false;
        }
    }
}
