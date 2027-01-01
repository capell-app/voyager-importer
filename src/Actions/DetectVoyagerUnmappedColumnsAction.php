<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\Layout;
use Illuminate\Database\Connection;

/**
 * Lists the source page and post columns whose content execution would refuse without `--skip-unmapped`: non-empty
 * columns the importer does not write itself and no contributor maps. A template column counts only when it does
 * not resolve to a layout on the target site, matching execution. Column names are schema, not customer data.
 */
final readonly class DetectVoyagerUnmappedColumnsAction
{
    public function __construct(
        private MapVoyagerColumnsAction $columnMapper,
        private ResolveVoyagerTemplateAction $templates,
    ) {}

    /**
     * @param  list<string>  $only
     * @return list<string> Entries such as `pages.excerpt`, sorted
     */
    public function handle(Connection $source, int $siteId, array $only): array
    {
        $schema = $source->getSchemaBuilder();
        $unmapped = [];
        foreach (['pages' => ImportVoyagerPagesAction::MAPPED_COLUMNS, 'posts' => ImportVoyagerPostsAction::MAPPED_COLUMNS] as $table => $mapped) {
            if (($only !== [] && ! in_array($table, $only, true)) || ! $schema->hasTable($table)) {
                continue;
            }

            $allowed = [...$mapped, ...$this->columnMapper->sourceColumns($table)];
            $candidates = array_values(array_diff($schema->getColumnListing($table), $allowed));
            if ($candidates === []) {
                continue;
            }

            $found = [];
            foreach ($source->table($table)->select($candidates)->cursor() as $item) {
                foreach ((array) $item as $field => $value) {
                    if (ImportVoyagerPostsAction::isUnset((string) $field, $value) || isset($found[$field])) {
                        continue;
                    }

                    if ($field === 'template' && is_string($value) && $this->templates->handle($value, $siteId) instanceof Layout) {
                        continue;
                    }

                    $found[$field] = true;
                }

                if (count($found) === count($candidates)) {
                    break;
                }
            }

            foreach (array_keys($found) as $field) {
                $unmapped[] = $table . '.' . $field;
            }
        }

        sort($unmapped);

        return $unmapped;
    }
}
