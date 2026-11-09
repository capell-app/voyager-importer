<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

final class VoyagerFixture
{
    public static function load(string $name): Connection
    {
        config(['database.connections.voyager_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('voyager_fixture');
        $db = DB::connection('voyager_fixture');
        /** @var array<string, list<string>> $tables */
        $tables = json_decode((string) file_get_contents(__DIR__ . '/' . $name . '.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($tables as $table => $columns) {
            $fields = array_map(static fn (string $column): string => '"' . str_replace('"', '""', $column) . '" TEXT', $columns);
            $db->statement('CREATE TABLE "' . str_replace('"', '""', $table) . '" (' . implode(', ', $fields) . ')');
        }
        if ($name !== 'lsp-schema') {
            $db->table('data_types')->insert(['id' => 1, 'name' => 'widgets', 'display_name_singular' => 'Widget', 'display_name_plural' => 'Widgets', 'details' => '{"scope":"published"}']);
            $db->table('data_rows')->insert(['id' => 1, 'data_type_id' => 1, 'field' => 'widget_belongsto_user_relationship', 'type' => 'relationship', 'display_name' => 'Owner', 'browse' => 1, 'read' => 1, 'edit' => 1, 'add' => 1, 'details' => '{"model":"App\\\\Models\\\\User","table":"users","type":"belongsTo","column":"owner_id","key":"id","label":"name"}']);
            $db->table('settings')->insert(['id' => 1, 'key' => 'admin.google_oauth_token', 'value' => 'synthetic-secret-value', 'type' => 'text', 'group' => 'admin']);
            $db->table('menus')->insert(['id' => 1, 'name' => 'admin']);
            $db->table('menu_items')->insert(['id' => 1, 'menu_id' => 1, 'title' => 'Example']);
        }

        return $db;
    }
}
