<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Actions\DetectVoyagerSchemaAction;
use Capell\VoyagerImporter\Actions\InventoryVoyagerAction;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Illuminate\Support\Facades\Artisan;

it('detects the schema and reports the inventory without secrets', function (string $fixture, bool $groups): void {
    $db = VoyagerFixture::load($fixture);
    $schema = (new DetectVoyagerSchemaAction)->handle($db);
    expect($schema->settingsGroup)->toBeTrue()->and($schema->menuItemParameters)->toBeTrue()
        ->and($schema->dataTypeDetails)->toBeTrue()->and($schema->userRoles)->toBeTrue()
        ->and($schema->permissionGroups)->toBe($groups);
    $report = (new InventoryVoyagerAction)->handle($db);
    if ($fixture !== 'lsp-schema') {
        expect(data_get($report, 'breads.0.relationships'))->toBe(1)
            ->and(data_get($report, 'breads.0.relationship_rows.0.type'))->toBe('belongsTo')
            ->and(data_get($report, 'breads.0.relationship_rows.0.table'))->toBe('users')
            ->and(data_get($report, 'settings.0.key'))->toBe('[redacted]')
            ->and(data_get($report, 'unsupported.0.reason'))->not->toBeEmpty();
    }
    foreach ([false, true] as $json) {
        expect(Artisan::call('voyager-importer:inventory', ['--connection' => 'voyager_fixture', '--json' => $json]))->toBe(0);
        $output = Artisan::output();
        expect($output)->not->toContain('synthetic-secret-value')->not->toContain('admin.google_oauth_token');
        if ($json) {
            expect(json_decode($output, true, flags: JSON_THROW_ON_ERROR))->toHaveKey('unsupported');
        } else {
            expect($output)->toContain('Unsupported');
        }
    }
})->with([['1.4.3', false], ['1.6.0', false], ['1.8.0', false], ['lsp-fork', true], ['lsp-schema', true]]);
