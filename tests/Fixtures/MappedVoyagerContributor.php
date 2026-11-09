<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Capell\VoyagerImporter\Contracts\VoyagerImportContributor;

final class MappedVoyagerContributor implements VoyagerImportContributor
{
    public function columns(): array
    {
        return [];
    }

    public function tables(): array
    {
        return [];
    }

    public function settings(): array
    {
        return ['site.colour' => 'design.accent'];
    }

    public function templates(): array
    {
        return [];
    }
}
