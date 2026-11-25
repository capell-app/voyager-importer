<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Bridges;

use Capell\Core\Facades\CapellCore;
use Capell\HtmlCache\Actions\MarkAllCachedUrlsStaleAction;
use Capell\HtmlCache\Actions\MarkCachedUrlsForSiteStaleAction;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Illuminate\Database\Eloquent\Model;

/**
 * The only place Voyager Importer names HTML Cache classes. Each method does nothing unless HTML Cache is
 * available and enabled.
 */
final class VoyagerHtmlCacheBridge
{
    /** @return class-string<Model>|null */
    public static function staleUrlClass(): ?string
    {
        if (! CapellCore::isPackageAvailable('capell-app/html-cache')) {
            return null;
        }

        if (! CapellCore::isPackageEnabled('capell-app/html-cache')) {
            return null;
        }

        return StaleCachedUrl::class;
    }

    public static function markSiteStale(int $siteId, string $reason): int
    {
        if (! CapellCore::isPackageAvailable('capell-app/html-cache')) {
            return 0;
        }

        return MarkCachedUrlsForSiteStaleAction::run($siteId, $reason);
    }

    public static function markAllStale(string $reason): int
    {
        if (! CapellCore::isPackageAvailable('capell-app/html-cache')) {
            return 0;
        }

        return MarkAllCachedUrlsStaleAction::run($reason);
    }
}
