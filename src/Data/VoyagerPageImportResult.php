<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Data;

use Capell\MigrationAssistant\Data\DatabaseRollbackChange;

final readonly class VoyagerPageImportResult
{
    /** @param array{created: int, updated: int, skipped: int, conflict: int} $counts
     * @param  list<DatabaseRollbackChange>  $changes
     * @param  list<string>  $skippedFields
     */
    public function __construct(public array $counts, public array $changes, public array $skippedFields = []) {}
}
