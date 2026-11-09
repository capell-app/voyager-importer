<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Capell\VoyagerImporter\Contracts\VoyagerImportContributor;

final class FakeVoyagerContributor implements VoyagerImportContributor
{
    public function columns(): array
    {
        return ['pages.hero' => 'hero'];
    }

    public function tables(): array
    {
        return ['widgets' => 'widgets'];
    }

    public function settings(): array
    {
        return ['site.title' => 'title'];
    }

    public function templates(): array
    {
        return ['page.home' => 'home'];
    }
}
