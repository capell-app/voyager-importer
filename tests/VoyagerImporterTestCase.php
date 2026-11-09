<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests;

use Capell\Core\Facades\CapellCore;
use Capell\MigrationAssistant\Tests\MigrationAssistantTestCase;
use Capell\VoyagerImporter\VoyagerImporterServiceProvider;
use Override;

abstract class VoyagerImporterTestCase extends MigrationAssistantTestCase
{
    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);
        CapellCore::forcePackageInstalled(VoyagerImporterServiceProvider::$packageName);
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [...parent::getPackageProviders($app), VoyagerImporterServiceProvider::class];
    }
}
