<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Contracts;

use Capell\VoyagerImporter\Data\VoyagerPlannedRecord;

/** The host prepares data using its reader. All persistence belongs to the built-in finite-plan writer. */
interface VoyagerDeclarativeImportContributor
{
    /** @return list<string> Host configuration keys which must remain unchanged between preview and execution. */
    public function configurationKeys(): array;

    /** @return list<VoyagerPlannedRecord> */
    public function records(string $readerConnection, int $siteId): array;
}
