<?php

declare(strict_types=1);
use Capell\VoyagerImporter\VoyagerImporterServiceProvider;

it('exposes the package service provider', function (): void {
    expect(class_exists(VoyagerImporterServiceProvider::class))->toBeTrue();
});
