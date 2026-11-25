<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Bridges;

use Capell\Blog\Models\Article;
use Capell\Core\Facades\CapellCore;
use Illuminate\Database\Eloquent\Model;

/**
 * The only place Voyager Importer names Blog classes. Each method yields nothing unless Blog is available.
 */
final class VoyagerBlogBridge
{
    /** @return class-string<Model>|null */
    public static function articleClass(): ?string
    {
        if (! CapellCore::isPackageAvailable('capell-app/blog')) {
            return null;
        }

        return Article::class;
    }

    public static function newArticle(): ?Model
    {
        if (! CapellCore::isPackageAvailable('capell-app/blog')) {
            return null;
        }

        return new Article;
    }

    public static function findArticle(int|string $id): ?Model
    {
        if (! CapellCore::isPackageAvailable('capell-app/blog')) {
            return null;
        }

        return Article::query()->withoutGlobalScopes()->find($id);
    }
}
