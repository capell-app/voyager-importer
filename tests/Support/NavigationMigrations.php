<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Support;

use LogicException;

/**
 * Builds the navigation tables from the navigation package's own migrations, in order, so the
 * schema follows that package instead of a hand-picked list that drifts as it adds migrations.
 */
final class NavigationMigrations
{
    public static function run(): void
    {
        $directory = dirname(__DIR__, 3) . '/navigation/database/migrations';
        $migrations = glob($directory . '/*.php') ?: [];

        throw_if($migrations === [], LogicException::class, 'No navigation migrations found in ' . $directory . '.');

        sort($migrations);

        foreach ($migrations as $migration) {
            (require $migration)->up();
        }
    }
}
