<?php

declare(strict_types=1);

use Capell\MigrationAssistant\Models\ImportSession;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Tests\Fixtures\ThrowingVoyagerContributor;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Illuminate\Support\Facades\Artisan;

it('asks for confirmation before execution and stops when declined', function (): void {
    VoyagerFixture::load('1.8.0');
    $this->artisan('voyager-importer:import', ['--execute' => true, '--source-label' => 'fixture', '--connection' => 'voyager_fixture', '--only' => 'settings'])
        ->expectsConfirmation('Execute this Voyager import?', 'no')->assertExitCode(1);
    expect(ImportSession::query()->where('source_environment', 'voyager-db')->count())->toBe(0);
});

it('requires force in production even when interaction is disabled', function (): void {
    VoyagerFixture::load('1.8.0');
    $this->app->instance('env', 'production');
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--source-label' => 'fixture', '--connection' => 'voyager_fixture', '--only' => 'settings', '--no-interaction' => true]))->toBe(1)
        ->and(ImportSession::query()->where('source_environment', 'voyager-db')->count())->toBe(0);
});

it('allows a forced execution in production', function (): void {
    VoyagerFixture::load('1.8.0');
    $this->app->instance('env', 'production');
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--source-label' => 'fixture', '--force' => true, '--connection' => 'voyager_fixture', '--only' => 'settings']))->toBe(0)
        ->and(ImportSession::query()->where('source_environment', 'voyager-db')->count())->toBe(1);
});

it('records a safe exception classification without its secret message', function (): void {
    VoyagerFixture::load('1.8.0');
    $this->app->tag([ThrowingVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--connection' => 'voyager_fixture', '--only' => 'settings', '--no-interaction' => true]))->toBe(1);
    $session = ImportSession::query()->where('source_environment', 'voyager-db')->firstOrFail();
    expect($session->failure_reason)->toContain('VoyagerSourceRowException')->not->toContain('synthetic-exception-secret');
});
