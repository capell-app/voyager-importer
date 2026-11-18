<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\TableName;
use Capell\HtmlCache\Actions\MarkAllCachedUrlsStaleAction;
use Capell\HtmlCache\Actions\MarkCachedUrlsForSiteStaleAction;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\DatabaseImportWriteGuard;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * An import saves pages, translations and URLs without firing the model events that normally invalidate the HTML
 * cache, so every cached URL of the target site is marked stale once the import has committed. A session without a
 * target site wrote global records, such as settings, that any page may render, so every cached URL is marked stale,
 * including URLs cached without a site.
 * Without the HTML cache package there is nothing to invalidate.
 */
final class InvalidateImportedVoyagerCachesAction
{
    public function handle(ImportSession $session): int
    {
        if (data_get($session->result_summary, 'changed_records') === 0) {
            return 0;
        }
        if (! CapellCore::isPackageEnabled('capell-app/html-cache')) {
            return 0;
        }
        if ($session->target_type === 'site' ? $session->target_id === null : $session->target_type !== null) {
            return 0;
        }

        if (! CapellCore::isPackageAvailable('capell-app/html-cache')) {
            return 0;
        }

        if (! Schema::hasTable(TableName::resolve('cached_model_urls'))) {
            return 0;
        }

        try {
            return $session->target_type === 'site'
                ? MarkCachedUrlsForSiteStaleAction::run($session->target_id, 'voyager_import')
                : MarkAllCachedUrlsStaleAction::run('voyager_import');
        } catch (Throwable $throwable) {
            if (DatabaseImportWriteGuard::isDedicated()) {
                throw $throwable;
            }
            // The import has committed; a failed invalidation must not report it as failed.
            logger()->warning('Voyager import could not mark cached URLs stale.', ['site_id' => $session->target_id, 'exception' => $throwable::class]);

            return 0;
        }
    }
}
