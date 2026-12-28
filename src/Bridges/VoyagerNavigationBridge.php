<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Bridges;

use Capell\Core\Facades\CapellCore;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\Navigation\Models\Navigation;
use Capell\Navigation\Support\SafeUrl;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * The only place Voyager Importer names Navigation classes. Each method yields nothing unless Navigation is
 * available.
 */
final class VoyagerNavigationBridge
{
    /** @return class-string<Model>|null */
    public static function navigationClass(): ?string
    {
        if (! CapellCore::isPackageAvailable('capell-app/navigation')) {
            return null;
        }

        return Navigation::class;
    }

    public static function isSafeUrl(string $url): bool
    {
        if (! CapellCore::isPackageAvailable('capell-app/navigation')) {
            return false;
        }

        return SafeUrl::isSafe($url);
    }

    /**
     * The keys of the menus on a site and language that this import does not own. A menu in the bin holds no key.
     *
     * @param  array<array-key, string>  $ownedIds
     * @return array<string, true>
     */
    public static function heldKeys(int $siteId, mixed $languageId, array $ownedIds): array
    {
        if (! CapellCore::isPackageAvailable('capell-app/navigation')) {
            return [];
        }

        /** @var array<string, true> $held */
        $held = [];
        foreach (Navigation::query()->where('site_id', $siteId)->where('language_id', $languageId)->get(['id', 'key']) as $navigation) {
            $key = $navigation->key;
            $navigationId = $navigation->getKey();
            if (! is_string($key) || ! is_int($navigationId) || in_array((string) $navigationId, $ownedIds, true)) {
                continue;
            }

            $held[$key] = true;
        }

        return $held;
    }

    /**
     * Saves one imported menu, refusing when another menu already holds its key. A menu in the bin does not.
     *
     * @param  array<string, mixed>  $attributes
     * @return Closure(Model): Model
     */
    public static function menuWriter(array $attributes): Closure
    {
        if (! CapellCore::isPackageAvailable('capell-app/navigation')) {
            return static fn (Model $navigation): Model => throw new ImportRefusedException('A destination navigation is unavailable.');
        }

        return static function (Model $navigation) use ($attributes): Model {
            if (! $navigation instanceof Navigation) {
                throw new ImportRefusedException('A destination navigation is unavailable.');
            }

            if (! $navigation->exists && Navigation::query()->where('key', $attributes['key'])->where('site_id', $attributes['site_id'])->where('language_id', $attributes['language_id'])->exists()) {
                throw new ImportRefusedException('A destination navigation already exists.');
            }

            $navigation->forceFill($attributes)->save();

            return $navigation;
        };
    }

    public static function findForRollback(int|string $id): Model
    {
        if (! CapellCore::isPackageAvailable('capell-app/navigation')) {
            throw new ImportRefusedException('A destination navigation is unavailable.');
        }

        return Navigation::query()->withoutGlobalScopes()->findOrFail($id);
    }
}
