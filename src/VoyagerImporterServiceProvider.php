<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter;

use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\MigrationAssistant\Support\ImportSessionExecutorRegistry;
use Capell\VoyagerImporter\Console\ImportVoyagerCommand;
use Capell\VoyagerImporter\Console\InventoryVoyagerCommand;
use Capell\VoyagerImporter\Console\MakeVoyagerResourceCommand;
use Capell\VoyagerImporter\Console\ReconcileLegacyVoyagerCommand;
use Capell\VoyagerImporter\Support\VoyagerDbImportExecutor;
use Override;
use Spatie\LaravelPackageTools\Package;

final class VoyagerImporterServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-voyager-importer';

    public static string $packageName = 'capell-app/voyager-importer';

    #[Override]
    public function packageRegistered(): void
    {
        $this->app->afterResolving(ImportSessionExecutorRegistry::class, static function (ImportSessionExecutorRegistry $registry): void {
            $registry->register(resolve(VoyagerDbImportExecutor::class), prepend: true);
        });
    }

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package->name(self::$name)->hasConfigFile('voyager-importer')->hasTranslations()->hasCommand(InventoryVoyagerCommand::class)->hasCommand(ImportVoyagerCommand::class)->hasCommand(ReconcileLegacyVoyagerCommand::class);

        // Read the config value rather than app()->environment(): metadata boot runs
        // before the application's environment binding exists.
        if (in_array(config('app.env'), ['local', 'dev', 'development', 'testing'], true)) {
            $package->hasCommand(MakeVoyagerResourceCommand::class);
        }
    }
}
