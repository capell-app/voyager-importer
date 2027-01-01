<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\Media;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Capell\VoyagerImporter\Support\VoyagerMediaReferences;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class RewriteImportedVoyagerJsonAction
{
    /** @param-out int $unmapped
     * @param-out int $nonMedia
     */
    public function handle(string $json, ImportSession $session, DatabaseSourceManifest $source, VoyagerImportOptions $options, ?int &$unmapped = null, ?int &$nonMedia = null): string
    {
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            $unmapped = substr_count($json, '/storage/');
            $nonMedia = 0;

            return $json;
        }

        $nonMedia = $this->nonMediaListValues($decoded);
        $host = resolve(VoyagerMediaReferences::class)->sourceHost(DB::connection($source->connection), $options->sourceHost);
        $paths = $this->paths($decoded, $host);
        $urls = [];
        foreach ($paths as $path) {
            $mapping = DB::table(TableName::resolve('import_source_keys'))->where('site_scope', 'site:' . $options->siteId)
                ->where('source_environment', $session->source_environment)->where('entity_type', 'media')
                ->where('source_key_hash', hash('sha256', $source->sourceKey((string) $path)))->first();
            if ($mapping === null && $options->skipUnmapped) {
                // The old address stays in the text and is counted for the result.
                continue;
            }

            if ($mapping === null || $mapping->target_class !== Media::class) {
                throw new ImportRefusedException('A JSON media reference has not been imported.');
            }

            $media = Media::query()->withoutGlobalScopes()->find($mapping->target_id);
            if (! $media instanceof Media || ! Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
                throw new ImportRefusedException('An imported media file is unavailable.');
            }

            $urls[$path] = $media->getUrl();
        }

        $rewritten = $urls === [] ? $json : resolve(RewriteVoyagerMediaUrlsAction::class)->json($json, $urls, $host);
        $normalised = str_replace('\\/', '/', $rewritten);
        $unmapped = substr_count(str_replace(array_values($urls), '', $normalised), '/storage/');

        return $rewritten;
    }

    /** @param array<array-key, mixed> $values */
    private function nonMediaListValues(array $values): int
    {
        $count = 0;
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $count += $this->nonMediaListValues($value);
            } elseif (is_int($key) && is_string($value) && $value !== '' && ! resolve(VoyagerMediaReferences::class)->looksLikePath($value)) {
                $count++;
            }
        }

        return $count;
    }

    /** @param array<array-key, mixed> $values
     * @return list<string>
     */
    private function paths(array $values, ?string $host): array
    {
        $paths = [];
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                array_push($paths, ...$this->paths($value, $host));

                continue;
            }

            if (! is_string($value) || (! str_contains($value, '/storage/') && ! is_int($key) && ! in_array($key, ['image', 'images', 'path', 'download_link', 'url'], true)) || $value === '') {
                continue;
            }

            if (str_contains($value, '/storage/')) {
                preg_match_all(VoyagerMediaReferences::PATTERN, $value, $matches, PREG_SET_ORDER);
                foreach ($matches as $match) {
                    if (resolve(VoyagerMediaReferences::class)->belongsToSource($match[0], $host)) {
                        $paths[] = $match[1];
                    }
                }

                continue;
            }

            if (preg_match('~^(?:https?:)?//~i', $value) === 1) {
                if (! resolve(VoyagerMediaReferences::class)->belongsToSource($value, $host)) {
                    continue;
                }

                $parsedPath = parse_url(str_starts_with($value, '//') ? 'https:' . $value : $value, PHP_URL_PATH);
                if (! is_string($parsedPath) || ! str_starts_with($parsedPath, '/storage/')) {
                    continue;
                }

                $value = $parsedPath;
            }

            if (is_int($key) && ! resolve(VoyagerMediaReferences::class)->looksLikePath($value)) {
                continue;
            }

            $paths[] = str_starts_with($value, '/storage/') ? substr($value, strlen('/storage/')) : $value;
        }

        return array_values(array_unique($paths));
    }
}
