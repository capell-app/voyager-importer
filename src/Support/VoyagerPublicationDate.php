<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * The day a published Voyager page or post went live. Voyager keeps no date of its own for that, and its sites show the
 * day the row was made, so that is the day readers and search engines know.
 */
final class VoyagerPublicationDate
{
    /** Older than any Voyager site: MySQL's zero date, or a value that is no date. */
    private const int FIRST_YEAR = 1990;

    public static function from(mixed $createdAt): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        if (! is_string($createdAt) || trim($createdAt) === '') {
            return $now;
        }

        try {
            $created = CarbonImmutable::parse($createdAt);
        } catch (Throwable) {
            return $now;
        }

        // A date still to come would take a page that is public in Voyager out of sight here.
        return $created->year < self::FIRST_YEAR || $created->isAfter($now) ? $now : $created;
    }
}
