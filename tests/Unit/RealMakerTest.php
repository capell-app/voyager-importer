<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Actions\PublishCapturedResourceAction;
use Capell\VoyagerImporter\Console\MakeVoyagerResourceCommand;
use Capell\VoyagerImporter\Support\ResourcePublicationFilesystem;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerOtherModel;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerWantedResourceModel;
use Capell\VoyagerImporter\Tests\Fixtures\WidgetModel;
use Filament\Commands\MakeResourceCommand;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Support\Commands\FileGenerators\FileGenerationFlag;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Tester\CommandTester;

it('refuses to publish when Filament normalises the requested model to a different class', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    config(['database.connections.maker_model_destination' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'maker_model_destination']);
    foreach (['wanted_widgets', 'other_widgets'] as $tableName) {
        Schema::connection('maker_model_destination')->create($tableName, function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
    }

    class_alias(VoyagerWantedResourceModel::class, 'App\\Models\\VoyagerWrongWidgetResource');
    class_alias(VoyagerOtherModel::class, 'App\\Models\\VoyagerWrongWidget');
    $source->table('data_types')->where('name', 'widgets')->update(['model_name' => 'App\\Models\\VoyagerWrongWidgetResource']);
    $source->table('data_rows')->insert(['id' => 2, 'data_type_id' => 1, 'field' => 'title', 'type' => 'text', 'display_name' => 'Voyager heading', 'browse' => 1, 'read' => 1, 'edit' => 1, 'add' => 1, 'details' => null]);

    $appPath = realpath(sys_get_temp_dir()) . '/voyager-model-identity-' . bin2hex(random_bytes(4));
    $resourceDirectory = $appPath . '/Filament/Resources';
    mkdir($resourceDirectory, 0777, true);
    $originalAppPath = app()->path();
    $originalPanels = resolve(PanelRegistry::class);
    $namespace = new ReflectionProperty(app(), 'namespace');
    $originalNamespace = $namespace->getValue(app());
    $namespace->setValue(app(), 'App\\');
    app()->useAppPath($appPath);
    app()->instance(PanelRegistry::class, new PanelRegistry);
    try {
        resolve(PanelRegistry::class)->register(Panel::make()->id('maker-identity')->path('maker-identity')->default()->discoverResources(in: $resourceDirectory, for: 'App\\Filament\\Resources'));
        Artisan::registerCommand(resolve(MakeVoyagerResourceCommand::class));
        $tester = new CommandTester(Artisan::all()['voyager-importer:make-resource']);
        $tester->setInputs(['title', 'no']);
        $status = $tester->execute(['data_type' => 'widgets', '--connection' => 'voyager_fixture']);
        expect($status)->not->toBe(0)
            ->and($tester->getDisplay())->toContain('App\\Models\\VoyagerWrongWidgetResource', 'App\\Models\\VoyagerWrongWidget')
            ->and(File::allFiles($resourceDirectory, true))->toBeEmpty();
    } finally {
        app()->useAppPath($originalAppPath);
        $namespace->setValue(app(), $originalNamespace);
        app()->instance(PanelRegistry::class, $originalPanels);
        File::deleteDirectory($appPath);
    }
});

it('applies Voyager metadata to the real resource generated in the selected panel only', function (string $layout): void {
    $source = VoyagerFixture::load('1.8.0');
    config(['database.connections.maker_real_destination' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'maker_real_destination']);
    Schema::connection('maker_real_destination')->create('widget_models', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
    });
    if (! class_exists('App\\Models\\VoyagerRealWidget', false)) {
        class_alias(WidgetModel::class, 'App\\Models\\VoyagerRealWidget');
    }

    $source->table('data_types')->where('name', 'widgets')->update(['model_name' => 'App\\Models\\VoyagerRealWidget']);
    $source->table('data_rows')->insert(['id' => 2, 'data_type_id' => 1, 'field' => 'title', 'type' => 'text', 'display_name' => 'Voyager heading', 'browse' => 1, 'read' => 1, 'edit' => 1, 'add' => 1, 'details' => null]);

    $appPath = realpath(sys_get_temp_dir()) . '/voyager-real-maker-' . bin2hex(random_bytes(4));
    $defaultDirectory = $appPath . '/Filament/Resources/VoyagerRealWidgets';
    $customDirectory = $appPath . '/Filament/CustomResources';
    mkdir($defaultDirectory, 0777, true);
    $sentinel = $defaultDirectory . '/Existing.php';
    file_put_contents($sentinel, "<?php\nTextInput::make('title'),\n");
    $original = file_get_contents($sentinel);
    $collision = $customDirectory . '/VoyagerRealWidgets/Schemas/VoyagerRealWidgetForm.php';
    if ($layout === 'collision') {
        mkdir(dirname($collision), 0777, true);
        file_put_contents($collision, 'pre-existing form');
    }

    $originalAppPath = app()->path();
    $originalPanels = resolve(PanelRegistry::class);
    $originalFlags = config('filament.file_generation.flags');
    $flags = match ($layout) {
        'outside' => [FileGenerationFlag::PANEL_RESOURCE_CLASSES_OUTSIDE_DIRECTORIES],
        'embedded' => [FileGenerationFlag::EMBEDDED_PANEL_RESOURCE_SCHEMAS, FileGenerationFlag::EMBEDDED_PANEL_RESOURCE_TABLES],
        default => [],
    };
    config(['filament.file_generation.flags' => $flags]);
    $namespace = new ReflectionProperty(app(), 'namespace');
    $originalNamespace = $namespace->getValue(app());
    $namespace->setValue(app(), 'App\\');
    app()->useAppPath($appPath);
    app()->instance(PanelRegistry::class, new PanelRegistry);

    $filesystem = null;
    $clusterName = null;
    $clusterDirectory = null;
    if ($layout === 'publish-failure') {
        expect(app()->bound(PublishCapturedResourceAction::class))->toBeFalse();
        $filesystem = new class extends ResourcePublicationFilesystem
        {
            /** @var list<string> */
            public array $published = [];

            #[Override]
            public function publish(string $source, string $destination): bool
            {
                if ($this->published !== []) {
                    return false;
                }

                if (! parent::publish($source, $destination)) {
                    return false;
                }

                $this->published[] = $destination;

                return true;
            }
        };
        app()->instance(PublishCapturedResourceAction::class, new PublishCapturedResourceAction($filesystem));
    }

    try {
        $panel = Panel::make()->id('maker-real')->path('maker-real')->default()->discoverResources(in: $customDirectory, for: 'App\\Filament\\CustomResources');
        if ($layout === 'cluster') {
            $clusterName = 'VoyagerFixture' . bin2hex(random_bytes(4));
            $clusterDirectory = $appPath . '/Filament/Clusters/' . $clusterName;
            mkdir($clusterDirectory, 0777, true);
            $clusterFile = $clusterDirectory . '/' . $clusterName . 'Cluster.php';
            file_put_contents($clusterFile, '<?php namespace App\\Filament\\Clusters\\' . $clusterName . '; class ' . $clusterName . 'Cluster extends \\Filament\\Clusters\\Cluster {}');
            require $clusterFile;
            $panel->discoverClusters(in: $appPath . '/Filament/Clusters', for: 'App\\Filament\\Clusters');
        }

        resolve(PanelRegistry::class)->register($panel);
        Artisan::registerCommand(resolve(MakeResourceCommand::class));
        Artisan::registerCommand(resolve(MakeVoyagerResourceCommand::class));
        $command = $this->artisan('voyager-importer:make-resource', ['data_type' => 'widgets', '--connection' => 'voyager_fixture'])
            ->expectsQuestion('What is the title attribute for this model?', 'title');
        if ($layout === 'cluster') {
            if ($clusterName === null) {
                throw new RuntimeException('Expected a cluster name.');
            }

            $cluster = 'App\\Filament\\Clusters\\' . $clusterName . '\\' . $clusterName . 'Cluster';
            $command->expectsConfirmation('Would you like to create this resource in a cluster?', 'yes')
                ->expectsSearch('Which cluster would you like to create this resource in?', $cluster, '', [$cluster]);
        }

        $command->expectsConfirmation('Would you like to generate a read-only view page for the resource?', 'no');
        if ($layout === 'collision') {
            $command->expectsOutputToContain($collision . ' already exists. No resource files were written.')->assertFailed()->run();
            expect(file_get_contents($collision))->toBe('pre-existing form')
                ->and(file_get_contents($sentinel))->toBe($original)
                ->and(is_file($customDirectory . '/VoyagerRealWidgets/VoyagerRealWidgetResource.php'))->toBeFalse();

            return;
        }

        if ($layout === 'publish-failure') {
            if ($filesystem === null) {
                throw new RuntimeException('Expected the publication failure fixture.');
            }

            $retained = $customDirectory . '/VoyagerRealWidgets/Schemas/VoyagerRealWidgetForm.php';
            $command->expectsOutputToContain('Retained files require inspection: ' . $retained)
                ->doesntExpectOutputToContain('Applied metadata for')->assertFailed()->run();
            expect($filesystem->published)->toBe([$retained])
                ->and((string) file_get_contents($retained))->toContain("->label('Voyager heading')")
                ->and(file_get_contents($sentinel))->toBe($original)
                ->and(is_file($customDirectory . '/VoyagerRealWidgets/VoyagerRealWidgetResource.php'))->toBeFalse();
            $staged = array_filter(File::allFiles($customDirectory, true), static fn (SplFileInfo $file): bool => str_starts_with($file->getFilename(), '.voyager-resource-'));
            expect($staged)->toBeEmpty();

            return;
        }

        $command->expectsOutputToContain('Applied metadata for 1 BREAD rows')->assertSuccessful()->run();

        $resourceDirectory = $layout === 'outside' ? 'VoyagerRealWidgetResource' : 'VoyagerRealWidgets';
        $root = $customDirectory;
        if ($layout === 'cluster') {
            if ($clusterDirectory === null) {
                throw new RuntimeException('Expected the cluster directory.');
            }

            $root = $clusterDirectory . '/Resources';
        }

        $form = $root . '/' . $resourceDirectory . '/Schemas/VoyagerRealWidgetForm.php';
        expect(file_get_contents($sentinel))->toBe($original)
            ->and(config('database.default'))->toBe('maker_real_destination')
            ->and(Schema::connection('maker_real_destination')->hasTable('data_rows'))->toBeFalse();
        if ($layout === 'embedded') {
            $resource = $root . '/' . $resourceDirectory . '/VoyagerRealWidgetResource.php';
            $table = $root . '/' . $resourceDirectory . '/Tables/VoyagerRealWidgetsTable.php';
            expect(is_file($resource))->toBeTrue()
                ->and((string) file_get_contents($resource))->toContain("TextInput::make('title')", "TextColumn::make('title')")
                ->and(substr_count((string) file_get_contents($resource), "->label('Voyager heading')"))->toBe(2)
                ->and(is_file($form))->toBeFalse()
                ->and(is_file($table))->toBeFalse();
        } else {
            expect(is_file($form))->toBeTrue()
                ->and((string) file_get_contents($form))->toContain("->label('Voyager heading')");
        }
    } finally {
        if ($layout === 'publish-failure') {
            app()->forgetInstance(PublishCapturedResourceAction::class);
        }

        app()->useAppPath($originalAppPath);
        config(['filament.file_generation.flags' => $originalFlags]);
        $namespace->setValue(app(), $originalNamespace);
        app()->instance(PanelRegistry::class, $originalPanels);
        File::deleteDirectory($appPath);
    }
})->with(['standard', 'outside', 'cluster', 'embedded', 'collision', 'publish-failure']);
