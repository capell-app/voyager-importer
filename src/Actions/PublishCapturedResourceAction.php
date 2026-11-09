<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\VoyagerImporter\Support\ResourcePublicationFilesystem;
use RuntimeException;
use Throwable;

/** Publishes a captured resource without replacing existing application files. */
final readonly class PublishCapturedResourceAction
{
    public function __construct(private ResourcePublicationFilesystem $filesystem) {}

    /** @param array<string, string> $files Absolute captured paths and their transformed contents. */
    public function handle(string $root, array $files, string $resourceFile): void
    {
        $root = $this->validPath($root);
        if ($files === [] || is_link($root)) {
            throw new RuntimeException('The captured resource has no safe destination.');
        }

        $relative = [];
        foreach ($files as $path => $contents) {
            if (! is_string($path) || ! is_string($contents)) {
                throw new RuntimeException('The captured resource contains an invalid file.');
            }

            $path = $this->validPath($path);
            if (! str_starts_with($path, $root . '/') || ! str_ends_with($path, '.php')) {
                throw new RuntimeException('A captured resource file is outside its selected directory.');
            }

            $relative[substr($path, strlen($root) + 1)] = $contents;
        }

        $resourceFile = $this->validPath($resourceFile);
        if (! array_key_exists($resourceFile, $files)) {
            throw new RuntimeException('The captured resource class is missing.');
        }

        $resourceRelative = substr($resourceFile, strlen($root) + 1);
        $resourceContents = $relative[$resourceRelative];
        unset($relative[$resourceRelative]);
        $relative[$resourceRelative] = $resourceContents;

        $createdDirectories = [];
        $createdFiles = [];
        $publishedFiles = [];
        $lock = null;
        try {
            $lockDirectory = realpath('/tmp');
            if ($lockDirectory === false) {
                throw new RuntimeException('Cannot resolve the resource publication lock directory.');
            }

            $lockPath = $lockDirectory . '/capell-voyager-resource-' . hash('sha256', $root) . '.lock';
            if (is_link($lockPath)) {
                throw new RuntimeException('Cannot acquire the resource publication lock.');
            }

            // This file contains no data. Readers may take an exclusive flock
            // on Unix, including when the last publisher had another UID.
            $previousUmask = umask(0022);
            try {
                // capell-security-scan: local-stream creates the publication lock file inside the resource root
                $lock = @fopen($lockPath, 'x');
            } finally {
                umask($previousUmask);
            }

            if (! is_resource($lock)) {
                // capell-security-scan: local-stream opens the existing publication lock file inside the resource root
                $lock = @fopen($lockPath, 'r');
            }

            if (! is_resource($lock) || ! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Cannot acquire the resource publication lock.');
            }

            $lockStat = fstat($lock);
            clearstatcache(true, $lockPath);
            $lockPathStat = @lstat($lockPath);
            if ($lockStat === false || $lockPathStat === false || ($lockStat['mode'] & 0170000) !== 0100000 || $this->pathIsLink($lockPath) || $lockStat['dev'] !== $lockPathStat['dev'] || $lockStat['ino'] !== $lockPathStat['ino']) {
                throw new RuntimeException('Cannot verify the resource publication lock.');
            }

            $physicalRoot = $this->createRoot($root, $createdDirectories);

            // Inspect the entire set before creating any resource files.
            foreach ($relative as $path => $_contents) {
                $destination = $physicalRoot . '/' . $path;
                $this->checkAncestors($physicalRoot, dirname($destination));
                if (file_exists($destination) || is_link($destination)) {
                    throw new RuntimeException('A resource destination already exists: ' . $destination);
                }
            }

            $staged = [];
            foreach ($relative as $path => $contents) {
                $destination = $physicalRoot . '/' . $path;
                $this->createDirectories($physicalRoot, dirname($destination), $createdDirectories);
                $this->checkAncestors($physicalRoot, dirname($destination));
                $stage = dirname($destination) . '/.voyager-resource-' . bin2hex(random_bytes(16));
                // capell-security-scan: local-stream stages a generated resource file beside its destination
                $stream = @fopen($stage, 'xb');
                if ($stream === false) {
                    throw new RuntimeException('Cannot stage a resource file: ' . $destination);
                }

                $stat = fstat($stream);
                if ($stat === false) {
                    fclose($stream);
                    throw new RuntimeException('Cannot identify a staged resource file; inspect it manually: ' . $stage);
                }

                $createdFiles[$stage] = ['dev' => $stat['dev'], 'ino' => $stat['ino'], 'hash' => null];
                $closed = false;
                try {
                    $length = strlen($contents);
                    $written = 0;
                    while ($written < $length) {
                        $count = fwrite($stream, substr($contents, $written));
                        if ($count === false || $count === 0) {
                            throw new RuntimeException('Cannot write a staged resource file: ' . $stage);
                        }

                        $written += $count;
                    }

                    if (! fflush($stream)) {
                        throw new RuntimeException('Cannot flush a staged resource file: ' . $stage);
                    }

                    $createdFiles[$stage]['hash'] = hash('sha256', $contents);
                } finally {
                    $closed = fclose($stream);
                }

                if (! $closed) {
                    throw new RuntimeException('Cannot close a staged resource file: ' . $stage);
                }

                $staged[$destination] = $stage;
            }

            // The resource class activates discovery; publish it only after
            // every dependent page, table and schema is in place.
            foreach ($staged as $destination => $stage) {
                $this->checkAncestors($physicalRoot, dirname($destination));
                if ($destination === $physicalRoot . '/' . $resourceRelative) {
                    foreach ($publishedFiles as $published => $identity) {
                        if (! $this->matchesOwned($published, $identity)) {
                            throw new RuntimeException('A generated dependency changed before resource activation: ' . $published);
                        }
                    }
                }

                if (! $this->filesystem->publish($stage, $destination)) {
                    throw new RuntimeException('Cannot publish a resource file without replacing it: ' . $destination);
                }

                $publishedFiles[$destination] = $createdFiles[$stage];
                if (! $this->removeOwned($stage, $createdFiles[$stage])) {
                    throw new RuntimeException('Cannot remove a staged resource file: ' . $stage);
                }

                unset($createdFiles[$stage]);
            }
        } catch (Throwable $throwable) {
            // An editor does not share our lock. Once a destination is visible,
            // pathname checks cannot safely guarantee that its contents remain
            // ours until unlink, so leave it for explicit inspection.
            $retained = array_keys($publishedFiles);
            foreach (array_reverse($createdFiles, true) as $path => $identity) {
                if (! $this->removeOwned($path, $identity)) {
                    $retained[] = $path;
                }
            }

            foreach (array_reverse($createdDirectories, true) as $path => $identity) {
                $current = @lstat($path);
                if ($current === false || $current['dev'] !== $identity['dev'] || $current['ino'] !== $identity['ino'] || ! @rmdir($path)) {
                    $retained[] = $path;
                }
            }

            $suffix = $retained === [] ? '' : ' Retained files require inspection: ' . implode(', ', $retained);
            throw new RuntimeException($throwable->getMessage() . $suffix, $throwable->getCode(), previous: $throwable);
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** Recheck the live filesystem because the lock path can change after opening. */
    private function pathIsLink(string $path): bool
    {
        clearstatcache(true, $path);

        return is_link($path);
    }

    private function validPath(string $path): string
    {
        if (! str_starts_with($path, '/') || str_contains($path, "\0") || str_contains($path, '//') || array_intersect(explode('/', $path), ['.', '..']) !== []) {
            throw new RuntimeException('Invalid resource publication path.');
        }

        return rtrim($path, '/') ?: '/';
    }

    /** @param array<string, array{dev: int, ino: int}> $created */
    private function createRoot(string $root, array &$created): string
    {
        $physical = '';
        foreach (array_filter(explode('/', $root), static fn (string $component): bool => $component !== '') as $component) {
            $physical .= '/' . $component;
            $this->makeDirectory($physical, $created);
        }

        return $physical === '' ? '/' : $physical;
    }

    /** @param array<string, array{dev: int, ino: int}> $created */
    private function createDirectories(string $root, string $directory, array &$created): void
    {
        $suffix = ltrim(substr($directory, strlen($root)), '/');
        $current = $root;
        foreach ($suffix === '' ? [] : explode('/', $suffix) as $component) {
            $current .= '/' . $component;
            $this->makeDirectory($current, $created);
        }
    }

    /** @param array<string, array{dev: int, ino: int}> $created */
    private function makeDirectory(string $path, array &$created): void
    {
        if (is_link($path)) {
            throw new RuntimeException('A resource directory is a symbolic link: ' . $path);
        }

        if (! is_dir($path)) {
            if (! @mkdir($path, 0777) || ($stat = @lstat($path)) === false) {
                throw new RuntimeException('Cannot create a resource directory: ' . $path);
            }

            $created[$path] = ['dev' => $stat['dev'], 'ino' => $stat['ino']];
        }

        if (! is_dir($path)) {
            throw new RuntimeException('Unsafe resource directory: ' . $path);
        }
    }

    private function checkAncestors(string $root, string $directory): void
    {
        if (is_link($root) || ! is_dir($root)) {
            throw new RuntimeException('Unsafe resource directory: ' . $root);
        }

        $suffix = ltrim(substr($directory, strlen($root)), '/');
        $current = $root;
        foreach ($suffix === '' ? [] : explode('/', $suffix) as $component) {
            $current .= '/' . $component;
            if (is_link($current) || (file_exists($current) && ! is_dir($current))) {
                throw new RuntimeException('Unsafe resource directory: ' . $current);
            }
        }
    }

    /** @param array{dev: int, ino: int, hash: ?string} $identity */
    private function removeOwned(string $path, array $identity): bool
    {
        if (! $this->matchesOwned($path, $identity)) {
            return false;
        }

        return @unlink($path);
    }

    /** @param array{dev: int, ino: int, hash: ?string} $identity */
    private function matchesOwned(string $path, array $identity): bool
    {
        $current = @lstat($path);
        if ($current === false) {
            return false;
        }

        return $identity['hash'] !== null && $current['dev'] === $identity['dev'] && $current['ino'] === $identity['ino'] && ! is_link($path) && @hash_file('sha256', $path) === $identity['hash'];
    }
}
