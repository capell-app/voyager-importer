<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;

final readonly class ResolveVoyagerSettingKeyAction
{
    public function __construct(private VoyagerContributorRegistry $contributors) {}

    /** @return array{string, string} */
    public function handle(string $sourceKey): array
    {
        if (! str_contains($sourceKey, '.')) {
            throw new ImportRefusedException('A source setting has an invalid key.');
        }
        [$sourceGroup] = explode('.', $sourceKey, 2);
        $mapped = null;
        foreach ($this->contributors->all() as $contributor) {
            $settings = $contributor->settings();
            if (! array_key_exists($sourceKey, $settings)) {
                continue;
            }
            if ($mapped !== null) {
                throw new ImportRefusedException('A source setting has multiple mappings.');
            }
            $mapped = $settings[$sourceKey];
        }
        $destination = $mapped ?? $sourceKey;
        if (! str_contains($destination, '.')) {
            $destination = $sourceGroup . '.' . $destination;
        }
        [$group, $name] = explode('.', $destination, 2);
        if ($group === '' || $name === '') {
            throw new ImportRefusedException('A destination setting has an invalid key.');
        }

        return [$group, $name];
    }
}
