<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\PageUrl;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Routes an imported page at a URL, journalled so that a rollback removes it again.
 */
final class ImportVoyagerPageUrlAction
{
    public static function normalise(string $url): string
    {
        return mb_strtolower($url);
    }

    /** The URL a source slug is routed at; the home page slug `/` maps to the site root. */
    public static function urlForSlug(string $slug): string
    {
        return $slug === '/' ? '/' : '/' . $slug;
    }

    /**
     * Whether a destination URL is taken, ignoring case so that `/About` collides with `/about` on every driver
     * (MySQL's collation already does; SQLite and PostgreSQL compare case-sensitively).
     */
    public static function urlTaken(int $siteId, int $languageId, string $url, mixed $exceptKey = null): bool
    {
        return PageUrl::query()
            ->where('site_id', $siteId)
            ->where('language_id', $languageId)
            ->whereRaw('LOWER(url) in (?, ?)', [self::normalise($url), mb_strtolower($url)])
            ->when($exceptKey !== null, static fn ($query) => $query->whereKeyNot($exceptKey))
            ->exists();
    }

    /** Whether the URL is taken by something other than this source key's own earlier import. */
    public function conflicts(ImportSession $session, string $entityType, string $key, int $siteId, int $languageId, string $url): bool
    {
        $own = DB::table(TableName::resolve('import_source_keys'))->where([
            'site_scope' => 'site:' . $siteId,
            'source_environment' => $session->source_environment,
            'entity_type' => $entityType,
            'source_key_hash' => hash('sha256', $key),
        ])->where('target_class', PageUrl::class)->value('target_id');

        return self::urlTaken($siteId, $languageId, $url, $own);
    }

    public function handle(ImportSession $session, string $entityType, string $key, int $siteId, int $languageId, Model $pageable, string $url): ?DatabaseRollbackChange
    {
        $urlData = ['url' => $url, 'site_id' => $siteId, 'language_id' => $languageId, 'pageable_type' => $pageable->getMorphClass(), 'pageable_id' => $pageable->getKey(), 'status' => true];
        $result = resolve(SourceKeyImporter::class)->import(
            $session,
            $entityType,
            $key,
            $urlData,
            PageUrl::class,
            static function (PageUrl $target) use ($urlData): PageUrl {
                if (self::urlTaken($urlData['site_id'], $urlData['language_id'], $urlData['url'], $target->exists ? $target->getKey() : null)) {
                    throw new ImportRefusedException('A destination page URL already exists.');
                }

                $target->forceFill([...$urlData, 'is_manual' => false])->save();

                return $target;
            },
        );
        if ($result->outcome === 'conflict') {
            throw new ImportRefusedException('A destination page URL has changed.');
        }

        if (! in_array($result->outcome, ['created', 'updated'], true)) {
            return null;
        }

        return new DatabaseRollbackChange(PageUrl::query()->withoutGlobalScopes()->findOrFail($result->targetId), $result->beforeImage, $result);
    }
}
