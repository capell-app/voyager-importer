<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Support;

use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Illuminate\Support\ServiceProvider;
use Override;

final class IsolatedRuntimeProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->instance(RuntimeRoleResolver::class, RuntimeRoleResolver::fromEnvironment());
    }
}
