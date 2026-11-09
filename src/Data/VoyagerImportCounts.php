<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Data;

use Capell\MigrationAssistant\Exceptions\ImportRefusedException;

final class VoyagerImportCounts
{
    private int $created = 0;

    private int $updated = 0;

    private int $skipped = 0;

    private int $conflict = 0;

    public function record(string $outcome, int $amount = 1): void
    {
        if ($amount < 0) {
            throw new ImportRefusedException('Import counts cannot be negative.');
        }
        match ($outcome) {
            'created' => $this->created += $amount,
            'updated' => $this->updated += $amount,
            'skipped' => $this->skipped += $amount,
            'conflict' => $this->conflict += $amount,
            default => throw new ImportRefusedException('Invalid source-key import outcome.'),
        };
    }

    /** @return array{created: int, updated: int, skipped: int, conflict: int} */
    public function toArray(): array
    {
        return ['created' => $this->created, 'updated' => $this->updated, 'skipped' => $this->skipped, 'conflict' => $this->conflict];
    }
}
