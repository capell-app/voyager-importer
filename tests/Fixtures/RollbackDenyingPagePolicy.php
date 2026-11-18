<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

final class RollbackDenyingPagePolicy
{
    public function delete(): bool
    {
        return false;
    }
}
