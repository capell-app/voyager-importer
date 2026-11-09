<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Tests\Fixtures\FakeVoyagerContributor;

it('discovers contributors registered by the host', function (): void {
    $this->app->tag([FakeVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    $registry = $this->app->make(VoyagerContributorRegistry::class);
    expect($registry->all())->toHaveCount(1)->and($registry->all()[0]->columns())->toBe(['pages.hero' => 'hero']);
});
