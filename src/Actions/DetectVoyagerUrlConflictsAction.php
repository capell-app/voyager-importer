<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Lists the source pages and posts whose URL is already taken in the destination site, using the same
 * case-insensitive comparison as execution. URLs and slugs, translated slugs included, are not customer data, so
 * they are safe to show in reports and are deliberately exempt from the redaction that source values get.
 */
final class DetectVoyagerUrlConflictsAction
{
    /**
     * @param  list<string>  $only  selected entities; empty means all
     * @param  array<string, string>  $localeMap  source locale => destination language code, for translated slugs
     * @return list<array{entity: string, source_id: string, url: string, home: bool, duplicate?: bool}>
     */
    public function handle(Connection $source, int $siteId, ?string $postUrlPrefix, array $only = [], ?DatabaseSourceManifest $manifest = null, array $localeMap = []): array
    {
        $schema = $source->getSchemaBuilder();
        $site = Site::query()->find($siteId);
        if (! $site instanceof Site) {
            return [];
        }

        // URLs this importer created earlier are owned by it and are updated in place, not conflicts. Without a
        // manifest (a preview) every Voyager-imported URL of the site counts as owned.
        $owned = DB::table(TableName::resolve('import_source_keys'))
            ->where('site_scope', 'site:' . $siteId)
            ->where('source_environment', 'voyager-db')
            ->where('target_class', PageUrl::class)
            ->whereIn('entity_type', ['page-url', 'post-url', 'translation-url'])
            ->when($manifest instanceof DatabaseSourceManifest, static fn ($query) => $query->where('source_identity', $manifest?->sourceIdentity))
            ->pluck('target_id')
            ->map(static fn (mixed $id): string => is_int($id) || is_string($id) ? (string) $id : '')
            ->all();
        /** @var array<int|string, array<string, true>> $taken destination URLs by language */
        $taken = [];
        foreach (PageUrl::query()->where('site_id', $siteId)->get(['id', 'url', 'language_id']) as $existing) {
            if (! in_array(is_scalar($existing->getKey()) ? (string) $existing->getKey() : '', $owned, true)) {
                $language = $existing->language_id;
                $taken[is_int($language) || is_string($language) ? $language : 0][ImportVoyagerPageUrlAction::normalise(is_string($existing->url) ? $existing->url : '')] = true;
            }
        }

        $conflicts = [];
        /** @var array<int|string, array<string, true>> $seen source URLs already claimed by an earlier source row */
        $seen = [];
        $check = static function (string $entity, string $sourceId, int|string $language, string $url) use (&$conflicts, &$taken, &$seen): void {
            $normal = ImportVoyagerPageUrlAction::normalise($url);
            $home = $entity === 'pages' && $url === '/';
            if (isset($taken[$language][$normal])) {
                $conflicts[] = ['entity' => $entity, 'source_id' => $sourceId, 'url' => $url, 'home' => $home];
            } elseif (isset($seen[$language][$normal])) {
                $conflicts[] = ['entity' => $entity, 'source_id' => $sourceId, 'url' => $url, 'home' => $home, 'duplicate' => true];
            }

            $seen[$language][$normal] = true;
        };
        $blog = CapellCore::isPackageEnabled('capell-app/blog');
        $prefixes = ['pages' => null, 'posts' => rtrim($postUrlPrefix ?? '', '/')];
        // Soft-deleted source rows are never imported, so their translated slugs are never routed. This holds even when
        // only translations are selected and the rows themselves are not part of the run.
        $deleted = $this->softDeleted($source, array_keys($prefixes));
        foreach ($prefixes as $table => $prefix) {
            if (($table === 'posts' && ! $blog) || ($only !== [] && ! in_array($table, $only, true)) || ! $schema->hasTable($table) || ! $schema->hasColumn($table, 'slug')) {
                continue;
            }

            $columns = array_values(array_filter(['id', 'slug', $schema->hasColumn($table, 'deleted_at') ? 'deleted_at' : null]));
            foreach ($source->table($table)->orderBy('id')->select($columns)->cursor() as $row) {
                $row = (array) $row;
                $slug = $row['slug'] ?? null;
                $id = $row['id'] ?? null;
                if ((! is_string($id) && ! is_int($id)) || ($row['deleted_at'] ?? null) !== null) {
                    continue;
                }

                if (! is_string($slug) || $slug === '') {
                    continue;
                }

                $check($table, (string) $id, $site->language_id, $prefix === null ? ImportVoyagerPageUrlAction::urlForSlug($slug) : $prefix . '/' . $slug);
            }
        }

        if (($only === [] || in_array('translations', $only, true)) && $schema->hasTable('translations')) {
            $languages = Language::query()->whereIn('code', array_values($localeMap))->pluck('id', 'code');
            foreach ($source->table('translations')->where('column_name', 'slug')->whereIn('table_name', ['pages', 'posts'])->orderBy('id')->cursor() as $row) {
                $table = $row->table_name ?? null;
                $key = $row->foreign_key ?? null;
                $locale = $row->locale ?? null;
                $slug = $row->value ?? null;
                if (! is_string($table) || (! is_string($key) && ! is_int($key)) || ! is_string($locale) || ! is_string($slug) || $slug === '' || ($table === 'posts' && ! $blog) || isset($deleted[$table][(string) $key])) {
                    continue;
                }

                $language = isset($localeMap[$locale]) ? $languages->get($localeMap[$locale]) : null;
                if (! is_int($language) && ! is_string($language)) {
                    continue;
                }

                $check('translations', $table . ':' . $key . ':' . $locale, $language, ($table === 'posts' ? $prefixes['posts'] : '') . '/' . $slug);
            }
        }

        return $conflicts;
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, array<string, true>> soft-deleted source ids by table
     */
    private function softDeleted(Connection $source, array $tables): array
    {
        $schema = $source->getSchemaBuilder();
        $deleted = [];
        foreach ($tables as $table) {
            if (! $schema->hasTable($table) || ! $schema->hasColumn($table, 'deleted_at')) {
                continue;
            }

            foreach ($source->table($table)->whereNotNull('deleted_at')->pluck('id') as $id) {
                if (is_int($id) || is_string($id)) {
                    $deleted[$table][(string) $id] = true;
                }
            }
        }

        return $deleted;
    }
}
