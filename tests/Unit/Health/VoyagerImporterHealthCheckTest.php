<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Health\VoyagerImporterHealthCheck;
use Capell\VoyagerImporter\Support\VoyagerDbImportExecutor;

it('passes when the Voyager executor is compatible and resolvable', function (): void {
    $results = VoyagerImporterHealthCheck::runDiagnostics();

    expect(VoyagerImporterHealthCheck::passed())->toBeTrue()
        ->and($results)->toHaveCount(2)
        ->and($results->pluck('passed')->all())->toBe([true, true]);
});

it('fails with a remediation when the executor cannot be built', function (): void {
    $this->app->bind(VoyagerDbImportExecutor::class, static function (): never {
        throw new RuntimeException('unbuildable');
    });

    $result = (new VoyagerImporterHealthCheck)->executorResolvableCheck();

    expect($result->passed)->toBeFalse()
        ->and($result->remediation)->not->toBeNull()
        ->and(VoyagerImporterHealthCheck::passed())->toBeFalse();
});
