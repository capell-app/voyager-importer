<?php

declare(strict_types=1);

use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\VoyagerImporter\Support\VoyagerMediaWriteJournal;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerTestValues;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function journalDirectory(): string
{
    $directory = sys_get_temp_dir() . '/voyager-media-journal-' . Str::uuid()->toString();
    mkdir($directory, 0700, true);

    return $directory;
}

/** Writes a file on the fake public disk and returns the journal line a killed import would have left for it. */
function interruptedWrite(string $path, string $contents = 'synthetic'): string
{
    $disk = Storage::disk('public');
    $disk->put($path, $contents);

    $stat = lstat($disk->path($path));
    if ($stat === false) {
        throw new LogicException('Could not inspect the synthetic media file.');
    }

    return json_encode(['disk' => 'public', 'path' => $path, 'device' => $stat['dev'], 'inode' => $stat['ino']], JSON_THROW_ON_ERROR) . "\n";
}

it('removes media files an interrupted import created but never committed', function (): void {
    Storage::fake('public');
    $directory = journalDirectory();
    $site = Site::factory()->create();
    $committed = new Media;
    $committed->forceFill(['model_type' => $site->getMorphClass(), 'model_id' => $site->id, 'collection_name' => 'default', 'name' => 'kept', 'file_name' => 'kept.png', 'mime_type' => 'image/png', 'disk' => 'public', 'conversions_disk' => 'public', 'size' => 9, 'manipulations' => [], 'custom_properties' => [], 'generated_conversions' => [], 'responsive_images' => []])->save();
    $keptPath = $committed->getPathRelativeToRoot();
    $journal = interruptedWrite('9001/orphan.png') . interruptedWrite($keptPath) . interruptedWrite('9002/replaced.png');
    $disk = Storage::disk('public');
    rename($disk->path('9002/replaced.png'), $disk->path('9002/original.png'));
    $disk->put('9002/replaced.png', 'someone else');
    // A process killed while appending leaves a partial final line.
    file_put_contents($directory . '/interrupted.journal', $journal . '{"disk":"pub');

    expect(VoyagerMediaWriteJournal::recoverInterrupted($directory))->toBe(['removed' => 1, 'retained' => 2])
        ->and($disk->exists('9001/orphan.png'))->toBeFalse()
        ->and($disk->exists('9001'))->toBeFalse()
        ->and($disk->exists($keptPath))->toBeTrue()
        ->and($disk->get('9002/replaced.png'))->toBe('someone else')
        ->and(glob($directory . '/*.journal'))->toBe([]);
});

it('leaves the journal of an import that is still running untouched', function (): void {
    Storage::fake('public');
    $directory = journalDirectory();
    $disk = Storage::disk('public');
    $running = new VoyagerMediaWriteJournal($directory);
    $stream = fopen($disk->path('running.png'), 'xb');
    if ($stream === false) {
        throw new LogicException('Could not create the synthetic media file.');
    }

    $running->record('public', 'running.png', $stream);
    fclose($stream);

    expect(VoyagerMediaWriteJournal::recoverInterrupted($directory))->toBe(['removed' => 0, 'retained' => 0])
        ->and($disk->exists('running.png'))->toBeTrue()
        ->and(glob($directory . '/*.journal'))->toHaveCount(1);

    $running->commit();
    expect(glob($directory . '/*.journal'))->toBe([])
        ->and($disk->exists('running.png'))->toBeTrue();
});

it('removes the durable journal with the files when an import rolls back', function (): void {
    Storage::fake('public');
    $directory = journalDirectory();
    $disk = Storage::disk('public');
    $journal = new VoyagerMediaWriteJournal($directory);
    $disk->makeDirectory('9003');
    $stream = fopen($disk->path('9003/created.png'), 'xb');
    if ($stream === false) {
        throw new LogicException('Could not create the synthetic media file.');
    }

    $journal->record('public', '9003/created.png', $stream);
    fclose($stream);
    expect(file_get_contents(glob($directory . '/*.journal')[0] ?? ''))->toContain('9003/created.png');

    $journal->rollback();

    expect($disk->exists('9003/created.png'))->toBeFalse()
        ->and($disk->exists('9003'))->toBeFalse()
        ->and(glob($directory . '/*.journal'))->toBe([]);
});

it('keeps an interrupted journal when one of its files cannot be removed', function (): void {
    Storage::fake('public');
    $directory = journalDirectory();
    $line = interruptedWrite('9004/stuck.png');
    $disk = Storage::disk('public');
    chmod($disk->path('9004'), 0500);
    file_put_contents($directory . '/interrupted.journal', $line);
    try {
        expect(fn (): array => VoyagerMediaWriteJournal::recoverInterrupted($directory))->toThrow(ImportRefusedException::class)
            ->and(glob($directory . '/*.journal'))->toHaveCount(1);
    } finally {
        chmod($disk->path('9004'), 0700);
    }
});

it('cleans up media left by a killed import before the next media import writes, and leaves no journal behind', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    $directory = VoyagerMediaWriteJournal::defaultDirectory();
    if (! is_dir($directory)) {
        mkdir($directory, 0700, true);
    }

    $orphan = interruptedWrite('9101/killed-import.png');
    file_put_contents($directory . '/killed.journal', $orphan);
    Storage::disk('public')->put('images/test.png', VoyagerTestValues::png());
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN image TEXT');
    $source->table('pages')->insert(['id' => 1, 'image' => 'images/test.png']);
    $site = Site::factory()->create();

    try {
        expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0);
        $imported = Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->sole();

        expect(Storage::disk('public')->exists('9101/killed-import.png'))->toBeFalse()
            ->and(Storage::disk('public')->exists($imported->getPathRelativeToRoot()))->toBeTrue()
            ->and(glob($directory . '/*.journal'))->toBe([]);
    } finally {
        array_map(unlink(...), glob($directory . '/*.journal') ?: []);
    }
});

it('refuses an interrupted journal that names a path outside the media disk', function (): void {
    Storage::fake('public');
    $directory = journalDirectory();
    Storage::disk('public')->put('safe.png', 'synthetic');
    file_put_contents($directory . '/tampered.journal', json_encode(['disk' => 'public', 'path' => '../outside.png', 'device' => 1, 'inode' => 1], JSON_THROW_ON_ERROR) . "\n");

    expect(fn (): array => VoyagerMediaWriteJournal::recoverInterrupted($directory))->toThrow(ImportRefusedException::class, 'An interrupted media journal is invalid.')
        ->and(glob($directory . '/*.journal'))->toHaveCount(1)
        ->and(Storage::disk('public')->exists('safe.png'))->toBeTrue();
});
