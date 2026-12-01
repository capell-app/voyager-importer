<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Capell\MigrationAssistant\Data\DatabaseRollbackChange;

/**
 * Collects what one declarative import transaction changed, per session scope, so the run can write an accurate rollback
 * report for each session: model changes, the role assignments it created and, for changes the rollback executor cannot
 * restore, manual instructions.
 */
final class VoyagerDeclarativeRollbackJournal
{
    /** @var array<string, list<DatabaseRollbackChange>> */
    private array $changes = [];

    /** @var array<string, list<array{role_id: int|string, model_type: string, model_id: int|string, team_id: int|string|null, mapping: array<string, mixed>}>> */
    private array $rolePairs = [];

    /** @var array<string, list<string>> */
    private array $manual = [];

    private bool $permissionsChanged = false;

    public function recordChange(string $scope, DatabaseRollbackChange $change): void
    {
        $this->changes[$scope][] = $change;
    }

    /** @param array{role_id: int|string, model_type: string, model_id: int|string, team_id: int|string|null, mapping: array<string, mixed>} $pair */
    public function recordRolePair(string $scope, array $pair): void
    {
        $this->rolePairs[$scope][] = $pair;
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

    /** @return list<array{role_id: int|string, model_type: string, model_id: int|string, team_id: int|string|null, mapping: array<string, mixed>}> */
    public function rolePairs(string $scope): array
    {
        return $this->rolePairs[$scope] ?? [];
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
