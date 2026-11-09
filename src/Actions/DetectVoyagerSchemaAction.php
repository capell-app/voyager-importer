<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\VoyagerImporter\Data\VoyagerSchema;
use Illuminate\Database\Connection;

final class DetectVoyagerSchemaAction
{
    public function handle(Connection $connection): VoyagerSchema
    {
        $schema = $connection->getSchemaBuilder();

        return new VoyagerSchema(
            $schema->hasTable('settings') && $schema->hasColumn('settings', 'group'),
            $schema->hasTable('menu_items') && $schema->hasColumn('menu_items', 'parameters'),
            $schema->hasTable('data_types') && $schema->hasColumn('data_types', 'details'),
            $schema->hasTable('user_roles'),
            $schema->hasTable('permission_groups'),
        );
    }
}
