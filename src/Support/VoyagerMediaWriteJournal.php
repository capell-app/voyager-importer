<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\VoyagerImporter\Data\VoyagerMediaWrite;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Tracks media files created inside an import transaction so they can be removed when it rolls back.
 *
 * A durable journal also writes each created file to a locked file on disk. A process that is killed mid-import cannot
 * run its rollback cleanup, so the next execution calls recoverInterrupted() to remove files whose media row was never
 * committed.
 */
final class VoyagerMediaWriteJournal
{
    /** @var list<VoyagerMediaWrite> */
    private array $writes = [];

    /** @var resource|null */
    private mixed $handle = null;

    private ?string $file = null;

    public function __construct(private readonly ?string $directory = null) {}

    public static function durable(): self
    {
        return new self(self::defaultDirectory());
    }

    public static function defaultDirectory(): string
    {
        return storage_path('framework/voyager-importer/media-journals');
    }

    /**
     * Removes media files left behind by an import process that stopped before its rollback cleanup ran.
     *
     * Journals still locked by a running import are left alone. A file is kept when a committed media row owns it or
     * when it was replaced after the interrupted import created it.
     *
     * @return array{removed: int, retained: int}
     */
    public static function recoverInterrupted(?string $directory = null): array
    {
        $directory ??= self::defaultDirectory();
        $removed = 0;
        $retained = 0;
        foreach (glob($directory . '/*.journal') ?: [] as $file) {
            // capell-security-scan: local-stream reads an interrupted journal in the local storage journal directory
            $handle = @fopen($file, 'r+b');
            if ($handle === false) {
                throw new ImportRefusedException('Cannot open an interrupted media journal.');
            }

            try {
                if (! flock($handle, LOCK_EX | LOCK_NB)) {
                    continue;
                }

                $unresolved = 0;
                foreach (self::entries($handle) as $write) {
                    $outcome = self::recover($write);
                    $removed += $outcome === 'removed' ? 1 : 0;
                    $retained += $outcome === 'retained' ? 1 : 0;
                    $unresolved += $outcome === 'unresolved' ? 1 : 0;
                }

                if ($unresolved > 0) {
                    throw new ImportRefusedException('Failed to clean up ' . $unresolved . ' media files left by an interrupted import.');
                }

                if (! unlink($file)) {
                    throw new ImportRefusedException('Cannot remove an interrupted media journal.');
                }
            } finally {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }

        return ['removed' => $removed, 'retained' => $retained];
    }

    /** @param resource $stream */
    public function record(string $disk, string $path, mixed $stream): void
    {
        $stat = fstat($stream);
        if ($stat === false || ! is_int($stat['dev']) || ! is_int($stat['ino'])) {
            throw new ImportRefusedException('Cannot identify the newly created media file.');
        }

        $write = new VoyagerMediaWrite($disk, $path, $stat['dev'], $stat['ino']);
        $this->writes[] = $write;
        $this->persist($write);
    }

    /** Forgets the recorded files once the transaction that owns their media rows has committed. */
    public function commit(): void
    {
        $this->writes = [];
        $this->close();
    }

    /** Commits now when no transaction is open on the connection, otherwise once the outermost transaction commits. */
    public function commitAfter(ConnectionInterface $connection): void
    {
        if ($connection->transactionLevel() === 0 || ! method_exists($connection, 'afterCommit')) {
            $this->commit();

            return;
        }

        $connection->afterCommit($this->commit(...));
    }

    public function rollback(): void
    {
        $failures = [];
        foreach (array_reverse($this->writes) as $write) {
            try {
                if (self::removeCreated($write) !== 'removed') {
                    throw new ImportRefusedException('A created media file changed before cleanup.');
                }
            } catch (Throwable) {
                $failures[] = $write;
            }
        }

        $this->writes = $failures;
        if ($failures !== []) {
            throw new ImportRefusedException('Failed to clean up ' . count($failures) . ' imported media files.');
        }

        $this->close();
    }

    public function pendingCount(): int
    {
        return count($this->writes);
    }

    /**
     * @param  resource  $handle
     * @return list<VoyagerMediaWrite>
     */
    private static function entries(mixed $handle): array
    {
        $entries = [];
        $partial = false;
        rewind($handle);
        while (($line = fgets($handle)) !== false) {
            if (trim($line) === '') {
                continue;
            }

            // A process killed while appending leaves at most one partial final line; its file was never recorded.
            if ($partial) {
                throw new ImportRefusedException('An interrupted media journal is invalid.');
            }

            try {
                $entry = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $partial = true;

                continue;
            }

            if (! is_array($entry) || ! is_string($entry['disk'] ?? null) || ! is_string($entry['path'] ?? null) || ! is_int($entry['device'] ?? null) || ! is_int($entry['inode'] ?? null) || ! self::safeRelativePath($entry['path'])) {
                throw new ImportRefusedException('An interrupted media journal is invalid.');
            }

            $entries[] = new VoyagerMediaWrite($entry['disk'], $entry['path'], $entry['device'], $entry['inode']);
        }

        return $entries;
    }

    private static function safeRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, "\0")) {
            return false;
        }

        return ! in_array('..', explode('/', $path), true) && ! in_array('.', explode('/', $path), true);
    }

    /** @return 'removed'|'retained'|'unresolved' */
    private static function recover(VoyagerMediaWrite $write): string
    {
        if (self::committed($write)) {
            return 'retained';
        }

        // A file replaced since the interrupted import created it belongs to someone else, so it is kept.
        return match (self::removeCreated($write)) {
            'removed' => 'removed',
            'replaced' => 'retained',
            'unresolved' => 'unresolved',
        };
    }

    private static function committed(VoyagerMediaWrite $write): bool
    {
        $model = config('media-library.media_model', Media::class);
        if (! is_string($model) || ! is_a($model, Media::class, true)) {
            throw new ImportRefusedException('The configured media model is unavailable.');
        }

        return $model::query()->withoutGlobalScopes()
            ->where('disk', $write->disk)
            ->where('file_name', basename($write->path))
            ->get()
            ->contains(static fn (Media $media): bool => $media->getPathRelativeToRoot() === $write->path);
    }

    /** @return 'removed'|'replaced'|'unresolved' */
    private static function removeCreated(VoyagerMediaWrite $write): string
    {
        $filesystem = Storage::disk($write->disk);
        if (! $filesystem instanceof FilesystemAdapter || ! $filesystem->getAdapter() instanceof LocalFilesystemAdapter) {
            return 'unresolved';
        }

        $stat = @lstat($filesystem->path($write->path));
        if ($stat === false) {
            return 'removed';
        }

        if ($stat['dev'] !== $write->device || $stat['ino'] !== $write->inode) {
            return 'replaced';
        }

        if (! $filesystem->delete($write->path)) {
            return 'unresolved';
        }

        $directory = dirname($write->path);
        if ($directory !== '.' && $filesystem->files($directory) === [] && $filesystem->directories($directory) === []) {
            $filesystem->deleteDirectory($directory);
        }

        return 'removed';
    }

    private function persist(VoyagerMediaWrite $write): void
    {
        if ($this->directory === null) {
            return;
        }

        if ($this->handle === null) {
            if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
                throw new ImportRefusedException('Cannot create the media write journal directory.');
            }

            $file = $this->directory . '/' . Str::uuid()->toString() . '.journal';
            // capell-security-scan: local-stream creates this import's journal in the local storage journal directory
            $handle = @fopen($file, 'xb');
            if ($handle === false || ! flock($handle, LOCK_EX)) {
                throw new ImportRefusedException('Cannot create the media write journal.');
            }

            $this->handle = $handle;
            $this->file = $file;
        }

        if (! is_resource($this->handle)) {
            throw new ImportRefusedException('Cannot write the media write journal.');
        }

        $line = json_encode(['disk' => $write->disk, 'path' => $write->path, 'device' => $write->device, 'inode' => $write->inode], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        if (fwrite($this->handle, $line) !== strlen($line) || ! fflush($this->handle) || ! fsync($this->handle)) {
            throw new ImportRefusedException('Cannot write the media write journal.');
        }
    }

    private function close(): void
    {
        if (! is_resource($this->handle) || $this->file === null) {
            return;
        }

        $file = $this->file;
        unlink($file);
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
        $this->file = null;
    }
}
