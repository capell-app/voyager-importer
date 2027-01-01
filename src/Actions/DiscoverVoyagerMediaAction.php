<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\VoyagerImporter\Support\VoyagerMediaReferences;
use Capell\VoyagerImporter\Support\VoyagerSourceRowException;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use Throwable;

final class DiscoverVoyagerMediaAction
{
    /** @param array<string, array{entity: string, id: int|string|null}>|null $origins
     * @param-out array<string, array{entity: string, id: int|string|null}> $origins
     *
     * @return list<string>
     */
    public function handle(Connection $connection, ?array &$origins = null, ?string $sourceHost = null): array
    {
        $schema = $connection->getSchemaBuilder();
        $paths = [];
        $captureOrigins = $origins !== null;
        $origins = [];
        $references = resolve(VoyagerMediaReferences::class);
        $host = $references->sourceHost($connection, $sourceHost);
        foreach (['pages', 'posts', 'articles', 'page_media', 'users', 'settings', 'translations'] as $table) {
            if (! $schema->hasTable($table)) {
                continue;
            }

            $contributed = [];
            $columns = array_values(array_intersect(['image', 'images', 'body', 'body2', 'body3', 'avatar'], $schema->getColumnListing($table)));
            if (in_array($table, ['pages', 'posts'], true)) {
                $contributed = resolve(MapVoyagerColumnsAction::class)->sourceColumns($table);
                $columns = array_values(array_unique([...$columns, ...array_intersect($contributed, $schema->getColumnListing($table))]));
            }

            if ($table === 'settings' && $schema->hasColumn($table, 'type') && $schema->hasColumn($table, 'value')) {
                $columns = ['type', 'value'];
            }

            if ($table === 'translations' && $schema->hasColumn($table, 'table_name') && $schema->hasColumn($table, 'column_name') && $schema->hasColumn($table, 'value')) {
                $columns = ['table_name', 'column_name', 'value'];
            }

            if ($columns === []) {
                continue;
            }

            if ($schema->hasColumn($table, 'id')) {
                $columns[] = 'id';
            }

            foreach ($connection->table($table)->select($columns)->cursor() as $row) {
                try {
                    if (in_array($table, ['pages', 'posts'], true)) {
                        $contributed = resolve(MapVoyagerColumnsAction::class)->sourceColumns($table);
                        $columns = array_values(array_unique([...$columns, ...array_intersect($contributed, $schema->getColumnListing($table))]));
                    }

                    if ($table === 'settings' && ! in_array($row->type, ['image', 'file'], true)) {
                        continue;
                    }

                    if ($table === 'translations' && (! in_array($row->table_name, ['pages', 'posts'], true) || $row->column_name !== 'body')) {
                        continue;
                    }

                    foreach ($columns as $column) {
                        $value = $row->{$column};
                        if (in_array($column, ['type', 'id'], true) || ($table === 'translations' && $column !== 'value') || ! is_string($value) || $value === '') {
                            continue;
                        }

                        if (in_array($column, $contributed, true) && ! is_array(json_decode($value, true)) && ! str_starts_with($value, '/storage/')) {
                            continue;
                        }

                        if (str_starts_with($column, 'body') || $table === 'translations') {
                            preg_match_all(VoyagerMediaReferences::PATTERN, $value, $matches, PREG_SET_ORDER);
                            $values = [];
                            foreach ($matches as $match) {
                                if ($references->belongsToSource($match[0], $host)) {
                                    $values[] = $match[1];
                                }
                            }
                        } else {
                            $decoded = json_decode($value, true);
                            $values = is_array($decoded) ? $this->mediaValues($decoded) : [$value];
                        }

                        $expanded = [];
                        foreach ($values as $candidate) {
                            if (! is_string($candidate) || ! str_contains($candidate, '/storage/')) {
                                $expanded[] = $candidate;

                                continue;
                            }

                            preg_match_all(VoyagerMediaReferences::PATTERN, $candidate, $embedded, PREG_SET_ORDER);
                            foreach ($embedded as $match) {
                                if ($references->belongsToSource($match[0], $host)) {
                                    $expanded[] = $match[1];
                                }
                            }
                        }

                        $values = $expanded;
                        foreach ($values as $path) {
                            if (! is_string($path) || $path === '') {
                                continue;
                            }

                            if (preg_match('~^(?:https?:)?//~i', $path) === 1) {
                                if (! $references->belongsToSource($path, $host)) {
                                    continue;
                                }

                                $parsedPath = parse_url(str_starts_with($path, '//') ? 'https:' . $path : $path, PHP_URL_PATH);
                                if (! is_string($parsedPath) || ! str_starts_with($parsedPath, '/storage/')) {
                                    continue;
                                }

                                $path = $parsedPath;
                            }

                            $path = preg_replace('~^/?storage/~', '', $path);
                            if (is_string($path) && $path !== '') {
                                $decodedPath = rawurldecode($path);
                                if (str_contains($decodedPath, '\\') || str_contains($decodedPath, chr(0)) || str_starts_with($decodedPath, '/') || array_intersect(explode('/', $decodedPath), ['', '.', '..']) !== []) {
                                    throw new InvalidArgumentException('Unsafe Voyager media path.');
                                }

                                $paths['path:' . $path] = $path;
                                $rowId = $row->id ?? null;
                                $origins[$path] ??= ['entity' => $table, 'id' => is_string($rowId) || is_int($rowId) ? $rowId : null];
                            }
                        }
                    }
                } catch (Throwable $exception) {
                    if (! $captureOrigins && $exception instanceof InvalidArgumentException) {
                        throw $exception;
                    }

                    throw VoyagerSourceRowException::wrap($table, $row->id ?? null, $exception);
                }
            }
        }

        return array_values($paths);
    }

    /** @param array<array-key, mixed> $values
     * @return list<string>
     */
    private function mediaValues(array $values): array
    {
        $paths = [];
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                array_push($paths, ...$this->mediaValues($value));
            } elseif (is_string($value) && (str_contains($value, '/storage/') || (is_int($key) && resolve(VoyagerMediaReferences::class)->looksLikePath($value)) || in_array($key, ['image', 'path', 'download_link', 'url'], true))) {
                $paths[] = $value;
            }
        }

        return $paths;
    }
}
