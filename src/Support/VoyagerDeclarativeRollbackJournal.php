<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Capell\MigrationAssistant\Data\DatabaseRollbackChange;

/**
 * Collects what one declarative import transaction changed, per session scope, so the run can write an accurate rollback
 * report for each session. Changes the rollback executor cannot restore are kept as manual instructions instead.
 */
final class VoyagerDeclarativeRollbackJournal
{
    /** @var array<string, list<DatabaseRollbackChange>> */
    private array $changes = [];

    /** @var array<string, list<string>> */
    private array $manual = [];

    private bool $permissionsChanged = false;

    public function recordChange(string $scope, DatabaseRollbackChange $change): void
    {
        $this->changes[$scope][] = $change;
    }

    public function recordManual(string $scope, string $instruction): void
    {
        $this->manual[$scope][] = $instruction;
    }

    public function markPermissionsChanged(): void
    {
        $this->permissionsChanged = true;
    }

    /** @return list<DatabaseRollbackChange> */
    public function changes(string $scope): array
    {
        return $this->changes[$scope] ?? [];
    }

    /** @return list<string> */
    public function manual(string $scope): array
    {
        return $this->manual[$scope] ?? [];
    }

    public function permissionsChanged(): bool
    {
        return $this->permissionsChanged;
    }
}
