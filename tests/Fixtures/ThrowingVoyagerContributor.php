<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Capell\VoyagerImporter\Contracts\VoyagerImportContributor;
use RuntimeException;

final class ThrowingVoyagerContributor implements VoyagerImportContributor
{
    public function columns(): array
    {
        return [];
    }

    public function tables(): array
    {
        return [];
    }

    public function templates(): array
    {
        return [];
    }

    public function settings(): array
    {
        throw new RuntimeException('synthetic-exception-secret');
    }
}
