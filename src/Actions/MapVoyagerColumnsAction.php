<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Illuminate\Database\Eloquent\Model;

final readonly class MapVoyagerColumnsAction
{
    private const array PROTECTED_FIELDS = ['id', 'uuid', 'name', 'site_id', 'blueprint_id', 'layout_id', 'admin', 'visible_from', 'visible_until', 'deleted_at', 'created_at', 'updated_at'];

    public function __construct(private VoyagerContributorRegistry $contributors) {}

    /** @param array<string, mixed> $row
     * @return array<string, string|int|float|bool|null>
     */
    public function handle(string $sourceTable, array $row, Model $target): array
    {
        $mapped = [];
        foreach ($this->contributors->all() as $contributor) {
            foreach ($contributor->columns() as $source => $destination) {
                $prefix = $sourceTable . '.';
                if (! str_starts_with($source, $prefix)) {
                    continue;
                }
                $column = substr($source, strlen($prefix));
                if (! array_key_exists($column, $row)) {
                    continue;
                }
                if ($destination === '' || in_array($destination, self::PROTECTED_FIELDS, true)
                    || array_key_exists($destination, $mapped) || ! $target->getConnection()->getSchemaBuilder()->hasColumn($target->getTable(), $destination)) {
                    throw new ImportRefusedException('A contributed destination column is unavailable or protected.');
                }
                $value = $row[$column];
                if ($value !== null && ! is_scalar($value)) {
                    throw new ImportRefusedException('A contributed source column has an unsupported value.');
                }
                $mapped[$destination] = $value;
            }
        }

        return $mapped;
    }

    public function isProtected(string $field): bool
    {
        return $field === '' || in_array($field, self::PROTECTED_FIELDS, true);
    }

    /** @return list<string> */
    public function sourceColumns(string $sourceTable): array
    {
        $columns = [];
        foreach ($this->contributors->all() as $contributor) {
            foreach ($contributor->columns() as $source => $_destination) {
                $prefix = $sourceTable . '.';
                if (str_starts_with($source, $prefix)) {
                    $columns[] = substr($source, strlen($prefix));
                }
            }
        }

        return $columns;
    }
}
