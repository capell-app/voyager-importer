<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Facades\CapellCore;

/**
 * Names the Voyager entities that have source rows but will be skipped because the Capell package that stores them is
 * not enabled, so preview and execution report the skip instead of only counting it.
 */
final class ResolveVoyagerPackageSkipsAction
{
    public const array PACKAGES = ['posts' => 'capell-app/blog', 'menus' => 'capell-app/navigation'];

    /**
     * @param  array<string, int>  $counts  source rows per selected entity
     * @return array<string, string> entity => required package
     */
    public function handle(array $counts): array
    {
        $skipped = [];
        foreach (self::PACKAGES as $entity => $package) {
            if (($counts[$entity] ?? 0) > 0 && ! CapellCore::isPackageEnabled($package)) {
                $skipped[$entity] = $package;
            }
        }

        return $skipped;
    }

    /**
     * @param  array<string, string>  $skipped
     * @return list<string>
     */
    public function warnings(array $skipped): array
    {
        $warnings = [];
        foreach ($skipped as $entity => $package) {
            $warnings[] = (string) __('capell-voyager-importer::commands.skipped_without_package', ['entity' => $entity, 'package' => $package]);
        }

        return $warnings;
    }
}
