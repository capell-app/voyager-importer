<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Console;

use Capell\VoyagerImporter\Actions\ApplyVoyagerResourceMetadataAction;
use Capell\VoyagerImporter\Actions\PublishCapturedResourceAction;
use Capell\VoyagerImporter\Support\CaptureFilamentResourceCommand;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Override;
use Throwable;

final class MakeVoyagerResourceCommand extends Command
{
    private const array CORE_BREADS = ['users', 'roles', 'permissions', 'menus', 'menu_items', 'settings', 'media', 'data_types', 'data_rows', 'posts', 'pages', 'categories'];

    protected $signature = 'voyager-importer:make-resource {data_type} {--connection=}';

    #[Override]
    public function getDescription(): string
    {
        return (string) __('capell-voyager-importer::commands.maker');
    }

    public function handle(): int
    {
        $name = $this->argument('data_type');
        if (! is_string($name) || in_array($name, self::CORE_BREADS, true)) {
            $this->error((string) __('capell-voyager-importer::commands.maker_core'));

            return self::FAILURE;
        }

        $source = $this->option('connection');
        if (($source === null && $this->input->hasParameterOption('--connection')) || (is_string($source) && trim($source) === '')) {
            $this->error((string) __('capell-voyager-importer::commands.maker_source_connection'));

            return self::FAILURE;
        }

        if (is_string($source) && ! is_array(config('database.connections.' . $source))) {
            $this->error((string) __('capell-voyager-importer::commands.maker_source_unknown', ['connection' => $source]));

            return self::FAILURE;
        }

        $connection = DB::connection(is_string($source) ? $source : null);
        $schema = $connection->getSchemaBuilder();
        if (! $schema->hasTable('data_types') || ! $schema->hasTable('data_rows')) {
            $this->error((string) __('capell-voyager-importer::commands.maker_source_incomplete', ['connection' => $connection->getName()]));

            return self::FAILURE;
        }

        $type = $connection->table('data_types')->where('name', $name)->first();
        if ($type === null || ! is_string($type->model_name ?? null) || ! preg_match('/^App\\\\Models\\\\[A-Za-z][A-Za-z0-9_]*$/D', $type->model_name)) {
            $this->error((string) __('capell-voyager-importer::commands.maker_model'));

            return self::FAILURE;
        }

        $model = class_basename($type->model_name);
        if (! class_exists($type->model_name)) {
            $this->error((string) __('capell-voyager-importer::commands.maker_model'));

            return self::FAILURE;
        }

        $rows = $connection->table('data_rows')->where('data_type_id', $type->id)->orderBy('id')->get(['field', 'type', 'display_name', 'browse', 'read', 'edit', 'add', 'details']);
        $capture = resolve(CaptureFilamentResourceCommand::class);
        $capture->expectModel($type->model_name);
        try {
            $status = $this->call($capture, ['model' => $model, '--generate' => true]);
        } finally {
            $this->restorePrompts();
        }

        if ($status !== self::SUCCESS) {
            return $status;
        }

        $this->line((string) __('capell-voyager-importer::commands.maker_review', ['name' => Str::headline($name)]));

        $files = $capture->files();
        $directory = $capture->resourceDirectory();
        $resourceFile = $capture->resourceFile();
        if ($files === [] || $directory === null || $resourceFile === null) {
            $this->error((string) __('capell-voyager-importer::commands.maker_capture_missing'));

            return self::FAILURE;
        }

        $action = resolve(ApplyVoyagerResourceMetadataAction::class);
        $placed = [];
        $everywhere = array_map(static fn (object $row): string => (string) $row->field, $rows->all());
        foreach ($files as $path => $contents) {
            $relativePath = substr($path, strlen(rtrim($directory, '/')) + 1);
            if (str_contains('/' . $relativePath, '/Pages/')) {
                continue;
            }

            $result = $action->handle($contents, $rows);
            $files[$path] = $result['source'];
            // A row counts as placed when at least one generated file (form, table or resource) took it.
            $placed = array_merge($placed, array_diff($everywhere, $result['unapplied']));
        }

        $placed = array_values(array_unique($placed));
        $unplaced = array_values(array_diff($everywhere, $placed));
        try {
            resolve(PublishCapturedResourceAction::class)->handle($directory, $files, $resourceFile);
        } catch (Throwable $throwable) {
            $this->error((string) __('capell-voyager-importer::commands.maker_publish_failed', ['message' => $throwable->getMessage()]));

            return self::FAILURE;
        }

        $this->line((string) __('capell-voyager-importer::commands.maker_applied', ['count' => count($placed)]));
        if ($unplaced !== []) {
            $this->warn((string) __('capell-voyager-importer::commands.maker_unapplied', ['fields' => implode(', ', $unplaced)]));
        }

        return self::SUCCESS;
    }
}
