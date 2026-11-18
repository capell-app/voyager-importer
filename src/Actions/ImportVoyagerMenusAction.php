<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\SafeUrl;
use Capell\VoyagerImporter\Data\VoyagerImportCounts;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Capell\VoyagerImporter\Data\VoyagerMenuItem;
use Capell\VoyagerImporter\Data\VoyagerPageImportResult;
use Capell\VoyagerImporter\Support\VoyagerSourceRowException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Throwable;

final class ImportVoyagerMenusAction
{
    public function handle(ImportSession $session, DatabaseSourceManifest $source, VoyagerImportOptions $options): VoyagerPageImportResult
    {
        $counts = new VoyagerImportCounts;
        $changes = [];
        $skippedFields = [];
        if (! in_array('menus', $source->tables, true)) {
            return new VoyagerPageImportResult($counts->toArray(), $changes);
        }
        if (! CapellCore::isPackageAvailable('capell-app/navigation')) {
            return new VoyagerPageImportResult($counts->toArray(), $changes);
        }
        if ($options->siteId === null || $session->target_type !== 'site' || $session->target_id !== $options->siteId) {
            throw new ImportRefusedException('A target site is required for menus.');
        }
        $site = Site::query()->findOrFail($options->siteId);
        // Navigation itself treats its first blueprint as the default and never flags one, so prefer a flagged default and otherwise use that.
        $blueprint = Blueprint::query()->where('type', 'navigation')->orderByDesc('default')->orderBy('id')->first();
        if (! $blueprint instanceof Blueprint) {
            throw new ImportRefusedException('A navigation blueprint is required.');
        }
        $db = DB::connection($source->connection);
        foreach ($db->table('menus')->where('name', '!=', 'admin')->orderBy('id')->cursor() as $menu) {
            $id = $menu->id ?? null;
            try {
                $name = $menu->name ?? null;
                if ((! is_string($id) && ! is_int($id)) || ! is_string($name) || $name === '') {
                    throw new ImportRefusedException('A source menu has an invalid identity.');
                }
                $items = in_array('menu_items', $source->tables, true) ? $this->items($db, (string) $id, $options, $skippedFields) : [];
                $attributes = ['key' => $name, 'name' => $name, 'site_id' => $site->id,
                    'language_id' => $site->language_id, 'blueprint_id' => $blueprint->id, 'items' => $items];
                $result = resolve(SourceKeyImporter::class)->import(
                    $session,
                    'menu',
                    $source->sourceKey((string) $id),
                    $attributes,
                    Navigation::class,
                    static function (Navigation $navigation) use ($attributes): Navigation {
                        if (! $navigation->exists && Navigation::query()->where('key', $attributes['key'])->where('site_id', $attributes['site_id'])->where('language_id', $attributes['language_id'])->exists()) {
                            throw new ImportRefusedException('A destination navigation already exists.');
                        }
                        if (! $navigation->exists && Navigation::onlyTrashed()->where('key', $attributes['key'])->where('site_id', $attributes['site_id'])->where('language_id', $attributes['language_id'])->exists()) {
                            throw new ImportRefusedException('A soft-deleted destination navigation holds this key; restore or purge it first.');
                        }
                        $navigation->forceFill($attributes)->save();

                        return $navigation;
                    },
                );
                $counts->record($result->outcome);
                if (in_array($result->outcome, ['created', 'updated'], true)) {
                    $target = Navigation::query()->withoutGlobalScopes()->findOrFail($result->targetId);
                    $changes[] = new DatabaseRollbackChange($target, $result->beforeImage, $result);
                }
            } catch (VoyagerSourceRowException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                throw VoyagerSourceRowException::wrap('menus', $id, $exception);
            }
        }

        return new VoyagerPageImportResult($counts->toArray(), $changes, $skippedFields);
    }

    /** @param list<string> $skippedFields
     * @return list<array<string, mixed>>
     */
    private function items(Connection $db, string $menuId, VoyagerImportOptions $options, array &$skippedFields): array
    {
        if (! CapellCore::isPackageAvailable('capell-app/navigation')) {
            return [];
        }

        /** @var array<string, VoyagerMenuItem> $nodes */
        $nodes = [];
        $dropped = [];
        foreach ($db->table('menu_items')->where('menu_id', $menuId)->orderBy('order')->orderBy('id')->cursor() as $row) {
            $id = $row->id ?? null;
            try {
                $parent = $row->parent_id ?? null;
                $title = $row->title ?? null;
                $route = $row->route ?? null;
                $url = $row->url ?? null;
                if ((! is_string($id) && ! is_int($id)) || ($parent !== null && ! is_string($parent) && ! is_int($parent)) || ! is_string($title)) {
                    throw new ImportRefusedException('A source menu item has invalid fields.');
                }
                if (is_string($route) && $route !== '') {
                    if (! Route::has($route)) {
                        if (! $options->skipUnmapped) {
                            throw new ImportRefusedException('A source menu route is unavailable.');
                        }
                        $skippedFields[] = 'menu_items:' . $id . ':route';
                        $dropped[(string) $id] = true;

                        continue;
                    }
                    $parameters = $row->parameters ?? null;
                    $decoded = is_string($parameters) && $parameters !== '' ? json_decode($parameters, true, flags: JSON_THROW_ON_ERROR) : [];
                    if (! is_array($decoded)) {
                        throw new ImportRefusedException('A source menu route has invalid parameters.');
                    }
                    foreach ($decoded as $value) {
                        if (! is_string($value) && ! is_int($value)) {
                            throw new ImportRefusedException('A source menu route has invalid parameters.');
                        }
                    }
                    $url = route($route, $decoded, false);
                }
                if (($url === null || (is_string($url) && trim($url) === '')) && ! (is_string($route) && $route !== '')) {
                    // Voyager dropdown headers carry no URL; keep them as non-navigating group items.
                    $url = '#';
                }
                if (! is_string($url) || ! SafeUrl::isSafe($url)) {
                    throw new ImportRefusedException('A source menu item has an unsafe URL.');
                }
                $target = $row->target ?? null;
                if ($target !== null && $target !== '' && ! in_array($target, ['_self', '_blank', '_parent'], true)) {
                    $skippedFields[] = 'menu_items:' . $id . ':target';
                    $target = null;
                }
                if (($row->icon_class ?? null) !== null && $row->icon_class !== '') {
                    $skippedFields[] = 'menu_items:' . $id . ':icon_class';
                }
                $node = new VoyagerMenuItem((string) $id, $parent === null || $parent === '' || $parent === '0' || $parent === 0 ? null : (string) $parent, $title, $url, is_string($target) && $target !== '' ? $target : null);
                if (isset($nodes[$node->id])) {
                    throw new ImportRefusedException('A source menu has duplicate item IDs.');
                }
                $nodes[$node->id] = $node;
            } catch (Throwable $exception) {
                throw VoyagerSourceRowException::wrap('menu_items', $id, $exception);
            }
        }
        // A dropped item takes its descendants with it, so none are left orphaned.
        do {
            $changed = false;
            foreach ($nodes as $nodeId => $node) {
                if ($node->parentId !== null && isset($dropped[$node->parentId])) {
                    $dropped[$nodeId] = true;
                    $skippedFields[] = 'menu_items:' . $nodeId . ':parent_route';
                    unset($nodes[$nodeId]);
                    $changed = true;
                }
            }
        } while ($changed);
        $seen = [];
        $tree = $this->children($nodes, null, $seen);
        if (count($seen) !== count($nodes)) {
            throw new ImportRefusedException('A source menu has orphaned or circular items.');
        }

        return $tree;
    }

    /** @param array<string, VoyagerMenuItem> $nodes
     * @param  array<string, bool>  $seen
     * @return list<array<string, mixed>>
     */
    private function children(array $nodes, ?string $parent, array &$seen): array
    {
        $children = [];
        foreach ($nodes as $node) {
            if ($node->parentId !== $parent) {
                continue;
            }
            if (isset($seen[$node->id])) {
                throw new ImportRefusedException('A source menu has circular items.');
            }
            $seen[$node->id] = true;
            $children[] = ['label' => $node->title, 'type' => preg_match('~^https?://~i', $node->url) === 1 ? 'external_link' : 'link', 'data' => ['url' => $node->url, ...($node->target !== null ? ['target' => $node->target] : [])], 'children' => $this->children($nodes, $node->id, $seen)];
        }

        return $children;
    }
}
