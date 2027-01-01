<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\StoreImportedMediaAction;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Exceptions\UnsupportedImportedMediaException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\VoyagerImporter\Data\VoyagerImportCounts;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Capell\VoyagerImporter\Data\VoyagerPageImportResult;
use Capell\VoyagerImporter\Exceptions\VoyagerFileLeftOutException;
use Capell\VoyagerImporter\Support\VoyagerImportConflictException;
use Capell\VoyagerImporter\Support\VoyagerMediaWriteJournal;
use Capell\VoyagerImporter\Support\VoyagerSourceRowException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Throwable;

final class ImportVoyagerMediaAction
{
    public function handle(ImportSession $session, DatabaseSourceManifest $source, VoyagerImportOptions $options, VoyagerMediaWriteJournal $journal): VoyagerPageImportResult
    {
        $counts = new VoyagerImportCounts;
        $changes = [];
        $skippedFields = [];
        if ($options->siteId === null || $session->target_type !== 'site' || $session->target_id !== $options->siteId) {
            throw new ImportRefusedException('A target site is required for media.');
        }

        $site = Site::query()->findOrFail($options->siteId);
        $disk = Storage::disk('public');
        if (! $disk instanceof FilesystemAdapter || ! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            throw new ImportRefusedException('The Voyager source disk must be local.');
        }

        $root = realpath($disk->path(''));
        if (! is_string($root)) {
            throw new ImportRefusedException('The Voyager source disk is unavailable.');
        }

        $origins = [];
        foreach (resolve(DiscoverVoyagerMediaAction::class)->handle(DB::connection($source->connection), $origins, $options->sourceHost) as $path) {
            try {
                $file = realpath($disk->path($path));
                if ($path === 'users/default.png' && ! is_string($file)) {
                    $counts->record('skipped');
                    $skippedFields[] = 'users:avatar: 1 skipped';

                    continue;
                }

                if (! is_string($file) || ! str_starts_with($file, $root . DIRECTORY_SEPARATOR) || ! is_file($file)) {
                    throw new VoyagerFileLeftOutException('missing or outside the source disk');
                }

                [$stream, $size, $hash] = $this->snapshot($file);
                try {
                    $attributes = ['path' => $path, 'checksum' => $hash, 'size' => $size, 'site_id' => $site->id];
                    $result = resolve(SourceKeyImporter::class)->import(
                        $session,
                        'media',
                        $source->sourceKey((string) $path),
                        $attributes,
                        Media::class,
                        static function (Media $candidate) use ($stream, $path, $hash, $size, $site, $journal): Media {
                            if ($candidate->exists) {
                                throw new VoyagerImportConflictException('Imported media cannot be replaced.');
                            }

                            return StoreImportedMediaAction::run($stream, basename($path), 'sha256-' . $hash, $size, $site, 'default', $candidate, $journal->record(...));
                        },
                    );
                    $target = Media::query()->withoutGlobalScopes()->findOrFail($result->targetId);
                    if ($result->outcome === 'skipped' && ! Storage::disk($target->disk)->exists($target->getPathRelativeToRoot())) {
                        throw new ImportRefusedException('An imported media file is missing.');
                    }

                    $counts->record($result->outcome);
                    if (in_array($result->outcome, ['created', 'updated'], true)) {
                        $changes[] = new DatabaseRollbackChange($target, $result->beforeImage, $result);
                    }
                } finally {
                    fclose($stream);
                }
            } catch (VoyagerImportConflictException) {
                $origin = $origins[$path] ?? ['entity' => 'media', 'id' => null];
                $sourceId = $origin['id'];
                $safeId = (is_int($sourceId) || is_string($sourceId)) && ctype_digit((string) $sourceId) ? (string) $sourceId : 'unknown';
                $counts->record('conflict');
                $skippedFields[] = $origin['entity'] . ':' . $safeId . ':media conflict';
            } catch (VoyagerFileLeftOutException|UnsupportedImportedMediaException $exception) {
                $origin = $origins[$path] ?? ['entity' => 'media', 'id' => null];
                $why = $exception instanceof VoyagerFileLeftOutException ? $exception->getMessage() : 'of a kind that cannot be imported, such as a PDF or SVG';
                if (! $options->skipUnmapped) {
                    throw VoyagerSourceRowException::wrap($origin['entity'], $origin['id'], new ImportRefusedException('A source file is ' . $why . '; use --skip-unmapped to leave it out and name it in the result.', 0, $exception));
                }

                $sourceId = $origin['id'];
                $safeId = (is_int($sourceId) || is_string($sourceId)) && ctype_digit((string) $sourceId) ? (string) $sourceId : 'unknown';
                $counts->record('skipped');
                $skippedFields[] = $origin['entity'] . ':' . $safeId . ':file left out (' . $why . ')';
            } catch (Throwable $exception) {
                $origin = $origins[$path] ?? ['entity' => 'media', 'id' => null];
                throw VoyagerSourceRowException::wrap($origin['entity'], $origin['id'], $exception);
            }
        }

        return new VoyagerPageImportResult($counts->toArray(), $changes, $skippedFields);
    }

    /** @return array{resource, int, string} */
    private function snapshot(string $file): array
    {
        $limit = config('migration-assistant.limits.max_media_bytes', 50 * 1024 * 1024);
        if (! is_int($limit) || $limit < 1) {
            throw new ImportRefusedException('The media size limit is invalid.');
        }

        // capell-security-scan: local-stream reads a realpath()-checked file on the local Voyager source disk
        $source = fopen($file, 'rb');
        if ($source === false) {
            throw new ImportRefusedException('A source media file cannot be opened.');
        }

        $snapshot = fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($snapshot === false) {
            fclose($source);
            throw new ImportRefusedException('A source media file cannot be buffered.');
        }

        $hash = hash_init('sha256');
        $size = 0;
        try {
            while (! feof($source)) {
                $chunk = fread($source, 1048576);
                if (! is_string($chunk)) {
                    throw new ImportRefusedException('A source media file cannot be read.');
                }

                $length = strlen($chunk);
                $size += $length;
                if ($size > $limit) {
                    throw new VoyagerFileLeftOutException('larger than the limit for imported files');
                }

                if (fwrite($snapshot, $chunk) !== $length) {
                    throw new ImportRefusedException('A source media file cannot be buffered.');
                }

                hash_update($hash, $chunk);
            }

            rewind($snapshot);
        } catch (Throwable $throwable) {
            fclose($snapshot);
            throw $throwable;
        } finally {
            fclose($source);
        }

        return [$snapshot, $size, hash_final($hash)];
    }
}
