<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Illuminate\Database\Connection;

/**
 * Lists the source translation locales that site execution would refuse: a locale with no `--locale-map` entry, or one
 * mapped to a language code the destination does not have. Only page translations, and post translations while Blog
 * is enabled, are checked, matching execution. Locale codes are configuration, not customer data.
 */
final class DetectVoyagerUnmappedLocalesAction
{
    /**
     * @param  array<string, string>  $localeMap
     * @return list<array{locale: string, language: string|null, reason: 'unmapped'|'missing_language'}>
     */
    public function handle(Connection $source, array $localeMap): array
    {
        $schema = $source->getSchemaBuilder();
        if (! $schema->hasTable('translations')) {
            return [];
        }

        $tables = CapellCore::isPackageEnabled('capell-app/blog') ? ['pages', 'posts'] : ['pages'];
        $locales = $source->table('translations')->whereIn('table_name', $tables)->distinct()->orderBy('locale')->pluck('locale')
            ->filter(static fn (mixed $locale): bool => is_string($locale) && $locale !== '')
            ->values()
            ->all();

        $issues = [];
        foreach ($locales as $locale) {
            $language = $localeMap[$locale] ?? null;
            if ($language === null) {
                $issues[] = ['locale' => $locale, 'language' => null, 'reason' => 'unmapped'];

                continue;
            }

            if (! Language::query()->where('code', $language)->exists()) {
                $issues[] = ['locale' => $locale, 'language' => $language, 'reason' => 'missing_language'];
            }
        }

        return $issues;
    }
}
