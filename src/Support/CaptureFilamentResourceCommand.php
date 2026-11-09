<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Filament\Commands\FileGenerators\Resources\ResourceClassGenerator;
use Filament\Commands\MakeResourceCommand;
use Filament\Support\Commands\Exceptions\FailureCommandOutput;
use Filament\Support\Commands\FileGenerators\Contracts\FileGenerator;
use Filament\Support\Commands\FileGenerators\Contracts\HasSkippedColumns;
use Override;
use Throwable;

/** Captures the paths selected by Filament without writing or replacing files. */
final class CaptureFilamentResourceCommand extends MakeResourceCommand
{
    /** @var array<string, string> */
    private array $files = [];

    private bool $consumed = false;

    private ?string $selectedResourceDirectory = null;

    private ?string $resourceFile = null;

    private ?string $expectedModel = null;

    public function expectModel(string $model): void
    {
        $this->expectedModel = $model;
    }

    /** @return array<string, string> */
    public function files(): array
    {
        return $this->files;
    }

    public function resourceDirectory(): ?string
    {
        return $this->selectedResourceDirectory;
    }

    public function resourceFile(): ?string
    {
        return $this->resourceFile;
    }

    #[Override]
    public function handle(): int
    {
        $this->files = [];
        $this->selectedResourceDirectory = null;
        $this->resourceFile = null;
        if ($this->consumed) {
            $this->components->error((string) __('capell-voyager-importer::commands.maker_capture_reuse'));

            return self::FAILURE;
        }

        $this->consumed = true;
        if ($this->option('force') || $this->option('model') || $this->option('migration') || $this->option('factory')) {
            $this->components->error((string) __('capell-voyager-importer::commands.maker_capture_mutation'));

            return self::FAILURE;
        }

        // Keep this sequence aligned with the supported Filament maker: its
        // final success message would otherwise precede publication of files.
        try {
            $this->configureModel();
            if ($this->expectedModel !== null && $this->modelFqn !== $this->expectedModel) {
                $this->components->error((string) __('capell-voyager-importer::commands.maker_model_mismatch', ['expected' => $this->expectedModel, 'actual' => $this->modelFqn]));

                return self::FAILURE;
            }

            $this->configureRecordTitleAttribute();
            $this->configurePanel(question: 'Which panel would you like to create this resource in?');
            $this->configureIsSimple();
            $this->configureIsNested();
            $this->configureCluster();
            $this->configureResourcesLocation(question: 'Which namespace would you like to create this resource in?');
            $this->configureParentResource();
            $this->ensurePanelDiscoversResourceLocation();
            $this->configureHasViewOperation();
            $this->configureIsGenerated();
            $this->configureIsSoftDeletable();
            $this->configureHasResourceClassesOutsideDirectories();
            $this->configureLocation();
            $this->configurePageRoutes();
            $this->createFormSchema();
            $this->createInfolistSchema();
            $this->createTable();
            $this->createResourceClass();
            $this->createManagePage();
            $this->createListPage();
            $this->createCreatePage();
            $this->createEditPage();
            $this->createViewPage();
        } catch (FailureCommandOutput) {
            $this->files = [];
            $this->resourceFile = null;

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->files = [];
            $this->resourceFile = null;

            throw $exception;
        }

        return $this->finishCapture();
    }

    /** @param string|array<string> $paths */
    #[Override]
    protected function checkForCollision(string|array $paths): bool
    {
        foreach ((array) $paths as $path) {
            if (file_exists($path) || is_link($path) || array_key_exists($path, $this->files)) {
                $this->components->error((string) __('capell-voyager-importer::commands.maker_capture_collision', ['path' => $path]));

                return true;
            }
        }

        return false;
    }

    #[Override]
    protected function writeFile(string $path, string|FileGenerator $contents): void
    {
        if (array_key_exists($path, $this->files)) {
            throw new FailureCommandOutput;
        }

        if ($contents instanceof FileGenerator) {
            if ($contents instanceof ResourceClassGenerator) {
                if ($this->resourceFile !== null) {
                    throw new FailureCommandOutput;
                }

                $this->resourceFile = $path;
            }

            $this->files[$path] = $contents->generate();
            if ($contents instanceof HasSkippedColumns) {
                $this->reportSkippedColumns($contents->getSkippedColumns());
            }

            return;
        }

        $this->files[$path] = $contents;
    }

    private function finishCapture(): int
    {
        if ($this->resourceFile === null) {
            $this->files = [];

            return self::FAILURE;
        }

        $this->selectedResourceDirectory = $this->resourcesDirectory;

        return self::SUCCESS;
    }

    private function ensurePanelDiscoversResourceLocation(): void
    {
        $panel = $this->panel;

        // Without a registered panel Filament writes to the application's own resource directory, which is the intended destination.
        if ($panel === null) {
            return;
        }

        $directories = array_merge($panel->getResourceDirectories(), $panel->getClusterDirectories());
        $namespaces = array_merge($panel->getResourceNamespaces(), $panel->getClusterNamespaces());
        foreach ($namespaces as $index => $namespace) {
            $namespace = rtrim($namespace, '\\');
            $directory = rtrim($directories[$index] ?? '', '/');
            if ($namespace === '' || $directory === '') {
                continue;
            }

            if ($this->resourcesNamespace === $namespace && rtrim($this->resourcesDirectory, '/') === $directory) {
                return;
            }

            if (str_starts_with($this->resourcesNamespace, $namespace . '\\')) {
                $suffix = str_replace('\\', '/', substr($this->resourcesNamespace, strlen($namespace) + 1));
                if (rtrim($this->resourcesDirectory, '/') === $directory . '/' . $suffix) {
                    return;
                }
            }
        }

        $this->components->error((string) __('capell-voyager-importer::commands.maker_panel_discovery', ['panel' => $panel->getId()]));

        throw new FailureCommandOutput;
    }
}
