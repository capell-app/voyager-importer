<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Contracts;

use Capell\VoyagerImporter\Data\VoyagerTableImportDefinition;

interface VoyagerTableImportContributor
{
    /** @return list<VoyagerTableImportDefinition> */
    public function tableImports(): array;
}
