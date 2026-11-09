<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Console;

use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\VoyagerImporter\Actions\ReconcileLegacyVoyagerSourceKeysAction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Override;
use Throwable;

final class ReconcileLegacyVoyagerCommand extends Command
{
    protected $signature = 'voyager-importer:reconcile-legacy {--connection=} {--source-label=} {--alias=} {--site-id=} {--forget-unmatched} {--json} {--execute} {--force}';

    #[Override]
    public function getDescription(): string
    {
        return (string) __('capell-voyager-importer::commands.reconcile');
    }

    public function handle(ReconcileLegacyVoyagerSourceKeysAction $action): int
    {
        $connection = $this->option('connection');
        $label = $this->option('source-label');
        $alias = $this->option('alias') ?? $connection;
        $siteId = $this->option('site-id');
        if (! is_string($connection) || $connection === '' || $connection === DB::getDefaultConnection()) {
            return $this->invalid('connection');
        }
        if (! is_string($label) || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $label) !== 1 || strlen($label) > 64) {
            return $this->invalid('source-label');
        }
        if (! is_string($alias) || $alias === '') {
            return $this->invalid('alias');
        }
        if ($siteId !== null && (! is_string($siteId) || filter_var($siteId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
            return $this->invalid('site-id');
        }
        $execute = (bool) $this->option('execute');
        if ($execute && ! $this->option('force') && (! $this->input->isInteractive() || ! $this->confirm((string) __('capell-voyager-importer::commands.confirm_reconcile')))) {
            $this->error((string) __('capell-voyager-importer::commands.production_force_required'));

            return self::FAILURE;
        }
        try {
            $result = $action->handle(DB::connection($connection), $connection, $alias, $label, is_string($siteId) ? (int) $siteId : null, $execute, (bool) $this->option('forget-unmatched'));
        } catch (ImportRefusedException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error((string) __('capell-voyager-importer::commands.reconcile_failed'));

            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $this->info($execute
                ? (string) __('capell-voyager-importer::commands.reconcile_done', $result)
                : (string) __('capell-voyager-importer::commands.reconcile_preview', $result));
            if ($result['unmatched'] > $result['forgotten']) {
                $this->warn((string) __('capell-voyager-importer::commands.reconcile_unmatched', ['count' => $result['unmatched'] - $result['forgotten']]));
            }
            if ($result['collisions'] > 0) {
                $this->warn((string) __('capell-voyager-importer::commands.reconcile_collisions', ['count' => $result['collisions']]));
            }
        }

        return $result['unmatched'] === $result['forgotten'] && $result['collisions'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function invalid(string $option): int
    {
        $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => $option]));

        return self::FAILURE;
    }
}
