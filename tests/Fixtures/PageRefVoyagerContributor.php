<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Capell\VoyagerImporter\Contracts\VoyagerImportContributor;
use Capell\VoyagerImporter\Contracts\VoyagerTableImportContributor;
use Capell\VoyagerImporter\Data\VoyagerTableImportDefinition;
use Capell\VoyagerImporter\Support\VoyagerSourceKeyResolver;

final class PageRefVoyagerContributor implements VoyagerImportContributor, VoyagerTableImportContributor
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
        return [];
    }

    public function templates(): array
    {
        return [];
    }

    public function tableImports(): array
    {
        return [
            new VoyagerTableImportDefinition('fixture_refs', ['id'], FakePageRef::class, ['title' => 'title', 'page_id' => 'page_id'], true, [
                'page_id' => static fn (mixed $value, VoyagerSourceKeyResolver $resolver): int|string|null => is_int($value) || is_string($value) ? $resolver->resolve('page', $value) : null,
            ]),
        ];
    }
}
