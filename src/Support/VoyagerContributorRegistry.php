<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\VoyagerImporter\Contracts\VoyagerImportContributor;
use Capell\VoyagerImporter\Contracts\VoyagerTableImportContributor;
use Capell\VoyagerImporter\Data\VoyagerTableImportDefinition;
use Illuminate\Contracts\Container\Container;

final readonly class VoyagerContributorRegistry
{
    public const string TAG = 'voyager-importer.contributors';

    public function __construct(private Container $container) {}

    /** @return list<VoyagerImportContributor> */
    public function all(): array
    {
        $contributors = [];
        foreach ($this->container->tagged(self::TAG) as $contributor) {
            if ($contributor instanceof VoyagerImportContributor) {
                $contributors[] = $contributor;
            }
        }

        return $contributors;
    }

    /** @return list<VoyagerTableImportDefinition> */
    public function tableImports(): array
    {
        $definitions = [];
        $seen = [];
        foreach ($this->all() as $contributor) {
            if (! $contributor instanceof VoyagerTableImportContributor) {
                continue;
            }
            foreach ($contributor->tableImports() as $definition) {
                if (isset($seen[$definition->sourceTable]) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $definition->sourceTable) !== 1 || $definition->identityColumns === []) {
                    throw new ImportRefusedException('Invalid or duplicate contributed source table.');
                }
                $seen[$definition->sourceTable] = true;
                $definitions[] = $definition;
            }
        }

        return $definitions;
    }
}
