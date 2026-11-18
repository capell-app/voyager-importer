<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

final class RollbackDenyingRolePolicy
{
    public function delete(): bool
    {
        return false;
    }
}
