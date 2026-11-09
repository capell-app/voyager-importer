<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\Layout;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;

final readonly class ResolveVoyagerTemplateAction
{
    public function __construct(private VoyagerContributorRegistry $contributors) {}

    public function handle(string $sourceTemplate, int $siteId): ?Layout
    {
        $key = null;
        foreach ($this->contributors->all() as $contributor) {
            $templates = $contributor->templates();
            if (! array_key_exists($sourceTemplate, $templates)) {
                continue;
            }
            if ($key !== null) {
                throw new ImportRefusedException('A source template has multiple mappings.');
            }
            $key = $templates[$sourceTemplate];
        }
        if ($key === null) {
            return null;
        }
        $layout = Layout::query()->where('site_id', $siteId)->where('key', $key)->first();
        if (! $layout instanceof Layout) {
            throw new ImportRefusedException('A mapped destination layout is unavailable.');
        }

        return $layout;
    }
}
