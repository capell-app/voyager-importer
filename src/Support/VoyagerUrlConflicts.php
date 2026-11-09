<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

final class VoyagerUrlConflicts
{
    private const int LIMIT = 20;

    /** @param list<array{entity: string, source_id: string, url: string, home: bool, duplicate?: bool}> $conflicts */
    public static function describe(array $conflicts): string
    {
        $parts = array_map(static fn (array $conflict): string => $conflict['entity'] . ' ' . $conflict['source_id'] . ' (' . $conflict['url'] . ($conflict['home'] ? ', home page: map manually' : '') . (($conflict['duplicate'] ?? false) ? ', duplicate in source' : '') . ')', array_slice($conflicts, 0, self::LIMIT));
        $more = count($conflicts) - self::LIMIT;

        return implode(', ', $parts) . ($more > 0 ? ' and ' . $more . ' more' : '');
    }
}
