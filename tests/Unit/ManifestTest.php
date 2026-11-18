<?php

declare(strict_types=1);

use Capell\Core\Support\Manifest\ManifestValidator;

it('declares its console commands and required dependency', function (): void {
    $path = dirname(__DIR__, 2);
    $manifest = capell_json_file_array($path . '/capell.json');
    $composer = capell_json_file_array($path . '/composer.json');
    (new ManifestValidator)->validate($manifest, $composer, 'capell-app/voyager-importer', $path . '/capell.json');
    expect(data_get($manifest, 'dependencies.requires'))->toContain('capell-app/migration-assistant')
        ->and(data_get($manifest, 'contributes.0.commands'))->toContain('voyager-importer:inventory', 'voyager-importer:import')
        // Inventory only reads a Voyager database, so a demo install must not run it against the app's own one.
        ->and(data_get($manifest, 'commands.demo'))->toBeNull();
});
