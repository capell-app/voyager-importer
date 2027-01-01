<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Illuminate\Database\Connection;

final class PreviewVoyagerAction
{
    public const array ENTITIES = ['users', 'roles', 'settings', 'media', 'pages', 'posts', 'translations', 'menus', 'redirects', 'tables'];

    /** @param list<string> $only
     * @return array<string, int>
     */
    public function handle(Connection $connection, array $only = [], ?string $sourceHost = null): array
    {
        $schema = $connection->getSchemaBuilder();
        $counts = [];
        foreach (self::ENTITIES as $entity) {
            if ($only !== [] && ! in_array($entity, $only, true)) {
                continue;
            }
            if ($entity === 'tables') {
                $counts[$entity] = 0;
                foreach (resolve(VoyagerContributorRegistry::class)->tableImports() as $definition) {
                    if ($schema->hasTable($definition->sourceTable)) {
                        $counts[$entity] += $connection->table($definition->sourceTable)->count();
                    }
                }
            } elseif ($entity === 'media') {
                $counts[$entity] = count(resolve(DiscoverVoyagerMediaAction::class)->handle($connection, sourceHost: $sourceHost));
            } elseif (! $schema->hasTable($entity)) {
                $counts[$entity] = 0;
            } elseif ($entity === 'menus') {
                $counts[$entity] = $connection->table('menus')->where('name', '!=', 'admin')->count();
            } else {
                $counts[$entity] = $connection->table($entity)->count();
            }
        }

        return $counts;
    }

    /**
     * Whether a preview plans nothing: every selected entity has no source rows, because its table is missing or
     * empty. Execution refuses the same case, so preview and execute never disagree about whether there is work.
     *
     * @param  array<string, int>  $counts
     */
    public function isEmpty(array $counts): bool
    {
        return array_sum($counts) === 0;
    }
}
