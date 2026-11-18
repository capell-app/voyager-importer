<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Illuminate\Database\Connection;

final class InventoryVoyagerAction
{
    private const array VOYAGER_TABLES = ['data_types', 'data_rows', 'settings', 'menus', 'menu_items', 'roles', 'users', 'user_roles', 'permissions', 'permission_role', 'permission_groups', 'translations', 'pages', 'posts', 'categories', 'media', 'migrations', 'password_resets', 'password_reset_tokens', 'failed_jobs', 'jobs', 'sessions'];

    /** @return array<string, mixed> */
    public function handle(Connection $connection): array
    {
        $schema = $connection->getSchemaBuilder();
        $breads = [];
        if ($schema->hasTable('data_types')) {
            foreach ($connection->table('data_types')->get() as $type) {
                $rows = $schema->hasTable('data_rows') ? $connection->table('data_rows')->where('data_type_id', $type->id)->get() : collect();
                $details = json_decode((string) ($type->details ?? ''), true);
                $relationships = [];
                foreach ($rows as $row) {
                    if ($row->type === 'relationship') {
                        $relationshipDetails = json_decode((string) ($row->details ?? ''), true);
                        $relationships[] = ['field' => $row->field, 'type' => is_array($relationshipDetails) ? ($relationshipDetails['type'] ?? null) : null, 'table' => is_array($relationshipDetails) ? ($relationshipDetails['table'] ?? null) : null];
                    }
                }

                $breads[] = ['name' => $type->name, 'rows' => $rows->count(), 'relationships' => $rows->where('type', 'relationship')->count(), 'relationship_rows' => $relationships, 'details_keys' => is_array($details) ? array_keys($details) : []];
            }
        }

        $settings = [];
        // Capell's own Spatie `settings` table has no `key` column; only Voyager's settings are inventoried.
        if ($schema->hasTable('settings') && $schema->hasColumn('settings', 'key')) {
            foreach ($connection->table('settings')->get(['key', 'type', ...($schema->hasColumn('settings', 'group') ? ['group'] : [])]) as $setting) {
                // Values are never read into reports, including apparently non-secret values.
                $settings[] = ['key' => preg_match('/token|secret|password|api[._-]?key|credential/i', (string) $setting->key) ? '[redacted]' : $setting->key, 'group' => $setting->group ?? null, 'type' => $setting->type ?? null];
            }
        }

        $menus = [];
        if ($schema->hasTable('menus')) {
            foreach ($connection->table('menus')->get() as $menu) {
                $menus[] = ['name' => $menu->name, 'items' => $schema->hasTable('menu_items') ? $connection->table('menu_items')->where('menu_id', $menu->id)->count() : 0];
            }
        }

        $tables = array_map(static fn (array $table): string => $table['name'], $schema->getTables());

        $unsupported = [];
        foreach (array_values(array_diff($tables, self::VOYAGER_TABLES)) as $table) {
            $unsupported[] = ['item' => $table, 'reason' => (string) __('capell-voyager-importer::commands.custom_table')];
        }

        foreach ($menus as $menu) {
            if ($menu['name'] === 'admin') {
                $unsupported[] = ['item' => 'admin', 'reason' => (string) __('capell-voyager-importer::commands.admin_menu')];
            }
        }

        $unsupported[] = ['item' => 'execution', 'reason' => (string) __('capell-voyager-importer::commands.execution_unavailable')];

        return ['schema' => get_object_vars((new DetectVoyagerSchemaAction)->handle($connection)), 'breads' => $breads, 'settings' => $settings, 'menus' => $menus, 'custom_tables' => array_values(array_diff($tables, self::VOYAGER_TABLES)), 'unsupported' => $unsupported];
    }
}
