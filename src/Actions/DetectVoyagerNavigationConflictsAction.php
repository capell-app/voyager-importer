<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\Navigation\Models\Navigation;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Lists the source menus whose navigation key is already held in the destination site, by a live navigation or by
 * a soft-deleted one. Execution refuses on both, so a preview names them first. Keys are not customer data, so they
 * are safe to show. A navigation this importer created earlier is updated in place and is not a conflict.
 */
final class DetectVoyagerNavigationConflictsAction
{
    /**
     * @return list<array{source_id: string, key: string, trashed: bool}>
     */
    public function handle(Connection $source, int $siteId, ?DatabaseSourceManifest $manifest = null): array
    {
        $schema = $source->getSchemaBuilder();
        if (! CapellCore::isPackageEnabled('capell-app/navigation')) {
            return [];
        }

        if (! CapellCore::isPackageAvailable('capell-app/navigation')) {
            return [];
        }

        if (! $schema->hasTable('menus')) {
            return [];
        }

        $site = Site::query()->find($siteId);
        if (! $site instanceof Site) {
            return [];
        }

        $owned = DB::table(TableName::resolve('import_source_keys'))
            ->where('site_scope', 'site:' . $siteId)
            ->where('source_environment', 'voyager-db')
            ->where('target_class', Navigation::class)
            ->where('entity_type', 'menu')
            ->when($manifest instanceof DatabaseSourceManifest, static fn ($query) => $query->where('source_identity', $manifest?->sourceIdentity))
            ->pluck('target_id')
            ->map(static fn (mixed $id): string => is_int($id) || is_string($id) ? (string) $id : '')
            ->all();
        /** @var array<string, array{live: bool, trashed: bool}> $held */
        $held = [];
        foreach (Navigation::query()->withTrashed()->where('site_id', $siteId)->where('language_id', $site->language_id)->get(['id', 'key', 'deleted_at']) as $navigation) {
            $key = $navigation->key;
            $navigationId = $navigation->getKey();
            if (! is_string($key) || ! is_int($navigationId) || in_array((string) $navigationId, $owned, true)) {
                continue;
            }

            $held[$key] = ['live' => ($held[$key]['live'] ?? false) || $navigation->deleted_at === null, 'trashed' => ($held[$key]['trashed'] ?? false) || $navigation->deleted_at !== null];
        }

        $conflicts = [];
        foreach ($source->table('menus')->where('name', '!=', 'admin')->orderBy('id')->cursor() as $menu) {
            $id = $menu->id ?? null;
            $name = $menu->name ?? null;
            if ((! is_string($id) && ! is_int($id)) || ! is_string($name) || ! isset($held[$name])) {
                continue;
            }

            $conflicts[] = ['source_id' => (string) $id, 'key' => $name, 'trashed' => ! $held[$name]['live']];
        }

        return $conflicts;
    }
}
