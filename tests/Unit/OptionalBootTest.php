<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Unit;

use Capell\Blog\Providers\BlogServiceProvider;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImportSessionExecutorRegistry;
use Capell\Navigation\Providers\NavigationServiceProvider;
use Capell\Tests\Support\Concerns\IsolatesTestbenchPaths;
use Capell\VoyagerImporter\Support\VoyagerDbImportExecutor;
use Capell\VoyagerImporter\Tests\Support\IsolatedRuntimeProvider;
use Capell\VoyagerImporter\VoyagerImporterServiceProvider;
use Orchestra\Testbench\TestCase;
use Override;

final class OptionalBootTest extends TestCase
{
    use IsolatesTestbenchPaths;

    public function test_executor_registers_without_optional_providers(): void
    {
        self::assertFalse($this->app->providerIsLoaded(BlogServiceProvider::class));
        self::assertFalse($this->app->providerIsLoaded(NavigationServiceProvider::class));
        self::assertInstanceOf(VoyagerDbImportExecutor::class, $this->app->make(ImportSessionExecutorRegistry::class)->executorFor(new ImportSession(['source_environment' => 'voyager-db'])));
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [IsolatedRuntimeProvider::class, VoyagerImporterServiceProvider::class];
    }
}
