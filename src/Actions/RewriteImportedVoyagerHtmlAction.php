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

final class RewriteImportedVoyagerHtmlAction
{
    /** @param-out int $unmapped */
    public function handle(string $html, ImportSession $session, DatabaseSourceManifest $source, VoyagerImportOptions $options, ?int &$unmapped = null): string
    {
        $references = resolve(VoyagerMediaReferences::class);
        $host = $references->sourceHost(DB::connection($source->connection), $options->sourceHost);
        preg_match_all(VoyagerMediaReferences::PATTERN, $html, $matches, PREG_SET_ORDER);
        /** @var array<string, string> $urls */
        $urls = [];
        foreach ($matches as $match) {
            if (! $references->belongsToSource($match[0], $host)) {
                continue;
            }

            $path = $match[1];
            $mapping = DB::table(TableName::resolve('import_source_keys'))->where('site_scope', 'site:' . $options->siteId)
                ->where('source_environment', $session->source_environment)->where('entity_type', 'media')
                ->where('source_key_hash', hash('sha256', $source->sourceKey((string) $path)))->first();
            if ($mapping === null && $options->skipUnmapped) {
                // The old address stays in the text and is counted for the result.
                continue;
            }

            if ($mapping === null || $mapping->target_class !== Media::class) {
                throw new ImportRefusedException('A referenced source media file has not been imported.');
            }

            $media = Media::query()->withoutGlobalScopes()->find($mapping->target_id);
            if (! $media instanceof Media || ! Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
                throw new ImportRefusedException('An imported media file is unavailable.');
            }

            $urls[$path] = $media->getUrl();
        }

        $rewritten = resolve(RewriteVoyagerMediaUrlsAction::class)->html($html, $urls, $host);
        $unmapped = substr_count(str_replace(array_values($urls), '', $rewritten), '/storage/');

        return $rewritten;
    }
}
