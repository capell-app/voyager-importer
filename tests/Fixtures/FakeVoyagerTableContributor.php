<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Capell\VoyagerImporter\Contracts\VoyagerImportContributor;
use Capell\VoyagerImporter\Contracts\VoyagerTableImportContributor;
use Capell\VoyagerImporter\Data\VoyagerTableImportDefinition;

final class FakeVoyagerTableContributor implements VoyagerImportContributor, VoyagerTableImportContributor
{
    public function columns(): array
    {
        return [];
    }

    public function tables(): array
    {
        return ['fixture_items' => 'fixture_items', 'fixture_notes' => 'fixture_notes'];
    }

    public function settings(): array
    {
        return [];
    }

    public function templates(): array
    {
        return [];
    }

    public function tableImports(): array
    {
        return [
            new VoyagerTableImportDefinition('fixture_items', ['id'], FakeImportedTableRow::class, ['title' => 'title'], true, ['title' => static fn (mixed $value): mixed => is_string($value) ? strtoupper($value) : $value]),
            new VoyagerTableImportDefinition('fixture_notes', ['id'], FakeImportedTableRow::class, ['title' => 'title'], true),
        ];
    }
}
