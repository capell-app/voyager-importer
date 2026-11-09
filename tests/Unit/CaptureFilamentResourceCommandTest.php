<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Console\MakeVoyagerResourceCommand;
use Capell\VoyagerImporter\Support\CaptureFilamentResourceCommand;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\WidgetModel;
use Filament\Commands\FileGenerators\Resources\Schemas\ResourceTableClassGenerator;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

it('captures real panel resource files without writing or overwriting them', function (string $collision): void {
    $originalDefault = DB::getDefaultConnection();
    config(['database.connections.capture_destination' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'capture_destination']);
    Schema::connection('capture_destination')->create('widget_models', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
    });
    if (! class_exists('App\\Models\\CaptureWidget', false)) {
        class_alias(WidgetModel::class, 'App\\Models\\CaptureWidget');
    }

    $appPath = realpath(sys_get_temp_dir()) . '/voyager-capture-' . bin2hex(random_bytes(4));
    mkdir($appPath, 0777, true);
    $originalAppPath = app()->path();
    $originalPanels = resolve(PanelRegistry::class);
    $namespace = new ReflectionProperty(app(), 'namespace');
    $originalNamespace = $namespace->getValue(app());
    $namespace->setValue(app(), 'App\\');
    app()->useAppPath($appPath);
    app()->instance(PanelRegistry::class, new PanelRegistry);
    try {
        $resources = $appPath . '/Filament/CustomResources';
        $form = $resources . '/CaptureWidgets/Schemas/CaptureWidgetForm.php';
        $existing = $collision === 'resource' ? $resources . '/CaptureWidgets/CaptureWidgetResource.php' : $form;
        if (in_array($collision, ['form', 'resource'], true)) {
            mkdir(dirname($existing), 0777, true);
            file_put_contents($existing, 'existing resource');
        }

        if ($collision === 'exception') {
            app()->bind(ResourceTableClassGenerator::class, static fn () => throw new RuntimeException('Synthetic table generation failure'));
        }

        resolve(PanelRegistry::class)->register(Panel::make()->id('capture')->path('capture')->default()->discoverResources(in: $resources, for: 'App\\Filament\\CustomResources'));
        $capture = resolve(CaptureFilamentResourceCommand::class);
        Artisan::registerCommand($capture);
        $options = ['model' => 'CaptureWidget', '--generate' => true];
        if ($collision === 'embedded') {
            $options['--embed-schemas'] = true;
            $options['--embed-table'] = true;
        }

        $command = $this->artisan('make:filament-resource', $options)
            ->expectsQuestion('What is the title attribute for this model?', 'title')
            ->expectsConfirmation('Would you like to generate a read-only view page for the resource?', 'no');

        if ($collision === 'exception') {
            expect(fn () => $command->run())->toThrow(RuntimeException::class, 'Synthetic table generation failure');
            expect($capture->files())->toBeEmpty()
                ->and($capture->resourceDirectory())->toBeNull()
                ->and(is_file($form))->toBeFalse();
        } elseif (in_array($collision, ['form', 'resource'], true)) {
            $command->assertFailed()->run();
            expect($capture->files())->toBeEmpty()
                ->and($capture->resourceDirectory())->toBeNull()
                ->and(file_get_contents($existing))->toBe('existing resource');
        } elseif ($collision === 'embedded') {
            $command->assertSuccessful()->run();
            $resource = $resources . '/CaptureWidgets/CaptureWidgetResource.php';
            expect($capture->files())->toHaveKey($resource)
                ->and($capture->resourceFile())->toBe($resource)
                ->and($capture->resourceDirectory())->toBe($resources)
                ->and($capture->files()[$resource])->toContain("TextInput::make('title')")
                ->and($capture->files())->not->toHaveKey($form)
                ->and(is_file($resource))->toBeFalse();
        } else {
            $command->assertSuccessful()->run();
            expect($capture->files())->toHaveKey($form)
                ->and($capture->resourceFile())->toBe($resources . '/CaptureWidgets/CaptureWidgetResource.php')
                ->and($capture->resourceDirectory())->toBe($resources)
                ->and($capture->files()[$form])->toContain("TextInput::make('title')")
                ->and(is_file($form))->toBeFalse();
        }
    } finally {
        DB::setDefaultConnection($originalDefault);
        DB::purge('capture_destination');
        app()->useAppPath($originalAppPath);
        $namespace->setValue(app(), $originalNamespace);
        app()->instance(PanelRegistry::class, $originalPanels);
        File::deleteDirectory($appPath);
    }
})->with(['none', 'form', 'resource', 'exception', 'embedded']);

it('refuses options that can mutate files outside resource capture', function (string $option): void {
    $capture = resolve(CaptureFilamentResourceCommand::class);
    Artisan::registerCommand($capture);
    expect(Artisan::call('make:filament-resource', ['model' => 'CaptureWidget', $option => true]))->toBe(1)
        ->and($capture->files())->toBeEmpty();
})->with(['--force', '--model', '--migration', '--factory']);

it('refuses to reuse an already invoked capture command', function (): void {
    $capture = resolve(CaptureFilamentResourceCommand::class);
    Artisan::registerCommand($capture);
    expect(Artisan::call('make:filament-resource', ['model' => 'CaptureWidget', '--force' => true]))->toBe(1)
        ->and(Artisan::call('make:filament-resource', ['model' => 'CaptureWidget']))->toBe(1)
        ->and(Artisan::output())->toContain('fresh command instance')
        ->and($capture->files())->toBeEmpty();
});

it('publishes only into a discovery location of the selected panel', function (bool $discoverSelected): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('data_types')->where('name', 'widgets')->update(['model_name' => 'App\\Models\\CaptureWidget']);
    $originalDefault = DB::getDefaultConnection();
    config(['database.connections.capture_destination' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'capture_destination']);
    Schema::connection('capture_destination')->create('widget_models', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
    });
    if (! class_exists('App\\Models\\CaptureWidget', false)) {
        class_alias(WidgetModel::class, 'App\\Models\\CaptureWidget');
    }

    $appPath = realpath(sys_get_temp_dir()) . '/voyager-panel-' . bin2hex(random_bytes(4));
    mkdir($appPath, 0777, true);
    $originalAppPath = app()->path();
    $originalPanels = resolve(PanelRegistry::class);
    $namespace = new ReflectionProperty(app(), 'namespace');
    $originalNamespace = $namespace->getValue(app());
    $namespace->setValue(app(), 'App\\');
    app()->useAppPath($appPath);
    app()->instance(PanelRegistry::class, new PanelRegistry);
    try {
        $selectedDirectory = $appPath . '/Filament/Selected/Resources';
        $otherDirectory = $appPath . '/Filament/Resources';
        $selected = Panel::make()->id('selected')->path('selected')->default();
        if ($discoverSelected) {
            $selected->discoverResources(in: $selectedDirectory, for: 'App\\Filament\\Selected\\Resources');
        }
        resolve(PanelRegistry::class)->register($selected);
        resolve(PanelRegistry::class)->register(Panel::make()->id('other')->path('other')->discoverResources(in: $otherDirectory, for: 'App\\Filament\\Resources'));
        Artisan::registerCommand(resolve(MakeVoyagerResourceCommand::class));

        $command = $this->artisan('voyager-importer:make-resource', ['data_type' => 'widgets', '--connection' => 'voyager_fixture'])
            ->expectsQuestion('What is the title attribute for this model?', 'title')
            ->expectsQuestion('Which panel would you like to create this resource in?', 'selected');
        if ($discoverSelected) {
            $command->expectsConfirmation('Would you like to generate a read-only view page for the resource?', 'no')->assertSuccessful()->run();
            expect(is_file($selectedDirectory . '/CaptureWidgets/CaptureWidgetResource.php'))->toBeTrue()
                ->and(is_dir($otherDirectory))->toBeFalse();
        } else {
            $command->expectsOutputToContain('Panel selected does not discover the resource location.')->assertFailed()->run();
            expect(File::allFiles($appPath))->toBeEmpty();
        }
    } finally {
        DB::setDefaultConnection($originalDefault);
        DB::purge('capture_destination');
        app()->useAppPath($originalAppPath);
        $namespace->setValue(app(), $originalNamespace);
        app()->instance(PanelRegistry::class, $originalPanels);
        File::deleteDirectory($appPath);
    }
})->with(['discovered' => true, 'not discovered' => false]);
