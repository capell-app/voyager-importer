<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Console;

use Capell\VoyagerImporter\Actions\InventoryVoyagerAction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Override;

final class InventoryVoyagerCommand extends Command
{
    protected $signature = 'voyager-importer:inventory {--connection=} {--json}';

    #[Override]
    public function getDescription(): string
    {
        return (string) __('capell-voyager-importer::commands.inventory');
    }

    public function handle(InventoryVoyagerAction $action): int
    {
        $connection = $this->option('connection');
        if (! is_string($connection) || $connection === '') {
            // Written to stderr so --json output stays parseable.
            $this->getOutput()->getErrorStyle()->warning((string) __('capell-voyager-importer::commands.inventory_default_connection'));
        }

        $inventory = $action->handle(DB::connection(is_string($connection) && $connection !== '' ? $connection : null));
        if ($this->option('json')) {
            $this->line(json_encode($inventory, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            foreach ($inventory as $section => $items) {
                $this->line((string) __('capell-voyager-importer::commands.sections.' . $section));
                $this->line(json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            }
        }

        return self::SUCCESS;
    }
}
