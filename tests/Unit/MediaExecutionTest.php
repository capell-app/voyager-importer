<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Actions\StoreImportedMediaAction;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Support\VoyagerMediaWriteJournal;
use Capell\VoyagerImporter\Tests\Fixtures\FakeVoyagerContributor;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerTestValues;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(UsesIsolatedMigrationDatabase::class);

it('streams each distinct local media file and leaves the old storage path available', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    $png = VoyagerTestValues::png();
    Storage::disk('public')->put('images/test.png', $png);
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN image TEXT');
    $source->table('pages')->insert(['id' => 1, 'image' => 'images/test.png', 'body' => '<img src="/storage/images/test.png">']);
    $site = Site::factory()->create();
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('super_admin'));
    $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
    Gate::before(static fn (): bool => true);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media', '--site-id' => (string) $site->id, '--actor-id' => (string) $actor->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($output, 'entities.media.created'))->toBe(1);
    $session = ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid($output))->firstOrFail();
    $media = Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->firstOrFail();
    expect(Storage::disk('public')->get('images/test.png'))->toBe($png)
        ->and(Storage::disk('public')->get($media->getPathRelativeToRoot()))->toBe($png);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.media.skipped'))->toBe(1);
    $result = ExecuteImportRollbackAction::run($session->rollbackReports()->firstOrFail(), actor: $actor);
    expect($result->skipped)->toBe([])->and($result->deleted)->toBe(1)
        ->and(Storage::disk('public')->get('images/test.png'))->toBe($png);
});

it('reports changed media as a conflict and continues importing other files', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    Storage::disk('public')->put('images/first.png', VoyagerTestValues::png());
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN image TEXT');
    $source->table('pages')->insert(['id' => 1, 'image' => 'images/first.png']);
    $site = Site::factory()->create();
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media', '--site-id' => (string) $site->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    Storage::disk('public')->put('images/first.png', VoyagerTestValues::png() . 'changed');
    Storage::disk('public')->put('images/second.png', VoyagerTestValues::png());
    $source->table('pages')->insert(['id' => 2, 'image' => 'images/second.png']);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($output, 'entities.media.conflict'))->toBe(1)
        ->and(data_get($output, 'entities.media.created'))->toBe(1)
        ->and(data_get($output, 'unmapped_fields'))->toContain('pages:1:media conflict');
});

it('does not overwrite an existing destination file during media import', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    $png = VoyagerTestValues::png();
    Storage::disk('public')->put('images/test.png', $png);
    $nextId = VoyagerTestValues::nextIntegerId(DB::table('media')->max('id'));
    Storage::disk('public')->put($nextId . '/test.png', 'existing synthetic file');
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN image TEXT');
    $source->table('pages')->insert(['id' => 1, 'image' => 'images/test.png']);
    $site = Site::factory()->create();
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media', '--site-id' => (string) $site->id, '--json' => true]))->toBe(1)
        ->and(Storage::disk('public')->get($nextId . '/test.png'))->toBe('existing synthetic file');
});

it('rewrites imported page HTML to the stored media URL', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    $png = VoyagerTestValues::png();
    Storage::disk('public')->put('images/test.png', $png);
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 1, 'title' => 'Media page', 'body' => '<img src="/storage/images/test.png">', 'status' => 'DRAFT']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media,pages', '--site-id' => (string) $site->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $page = Page::query()->where('name', 'Media page')->firstOrFail();
    $media = Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->firstOrFail();
    $translation = Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->firstOrFail();
    expect($translation->content)->toBe('<img src="' . $media->getUrl() . '">');
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.media.skipped'))->toBe(1)
        ->and(data_get($result, 'entities.pages.skipped'))->toBe(1);
});

it('removes files written by a failed media import without touching source files', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    $png = VoyagerTestValues::png();
    Storage::disk('public')->put('images/test.png', $png);
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN image TEXT');
    $source->table('pages')->insert([
        ['id' => 1, 'image' => 'images/test.png'],
        ['id' => 2, 'image' => 'images/missing.png'],
    ]);
    $site = Site::factory()->create();
    $before = Storage::disk('public')->allFiles();
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media', '--site-id' => (string) $site->id, '--json' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('pages', '2')->not->toContain('images/missing.png')
        ->and(Storage::disk('public')->allFiles())->toBe($before)
        ->and(Storage::disk('public')->get('images/test.png'))->toBe($png);
});

it('rewrites media paths in a contributor-mapped JSON column during execution', function (): void {
    $this->app->tag([FakeVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    Schema::table('pages', static function (Illuminate\Database\Schema\Blueprint $table): void {
        $table->text('hero')->nullable();
    });
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    Storage::disk('public')->put('images/test.png', VoyagerTestValues::png());
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN hero TEXT');
    $source->table('pages')->insert(['id' => 2, 'title' => 'JSON media page', 'body' => 'Content', 'status' => 'DRAFT', 'hero' => '{"image":"/storage/images/test.png"}']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media,pages', '--site-id' => (string) $site->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $page = Page::query()->where('name', 'JSON media page')->firstOrFail();
    $media = Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->firstOrFail();
    $hero = VoyagerTestValues::decodeJson($page->getAttribute('hero'));
    expect(data_get($hero, 'image'))->toBe($media->getUrl());
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.media.skipped'))->toBe(1)->and(data_get($result, 'entities.pages.skipped'))->toBe(1);
});

it('removes imported binaries when a later page write fails', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    $png = VoyagerTestValues::png();
    Storage::disk('public')->put('images/test.png', $png);
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN image TEXT');
    $source->table('pages')->insert(['id' => 1, 'title' => 'Unsupported image page', 'body' => 'Content', 'status' => 'DRAFT', 'image' => 'images/test.png']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $before = Storage::disk('public')->allFiles();
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media,pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(1)
        ->and(Storage::disk('public')->allFiles())->toBe($before)
        ->and(Storage::disk('public')->get('images/test.png'))->toBe($png)
        ->and(Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->count())->toBe(0);
});

it('removes imported binaries if an outer transaction later rolls back', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    Storage::disk('public')->put('images/test.png', VoyagerTestValues::png());
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN image TEXT');
    $source->table('pages')->insert(['id' => 1, 'image' => 'images/test.png']);
    $site = Site::factory()->create();
    $before = Storage::disk('public')->allFiles();
    DB::beginTransaction();
    try {
        expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0);
    } finally {
        DB::rollBack();
    }
    expect(Storage::disk('public')->allFiles())->toBe($before);
});

it('continues journal cleanup after a file has been replaced', function (): void {
    Storage::fake('public');
    $disk = Storage::disk('public');
    $journal = new VoyagerMediaWriteJournal;
    $first = fopen($disk->path('first.png'), 'xb');
    $second = fopen($disk->path('second.png'), 'xb');
    if ($first === false || $second === false) {
        throw new LogicException('Could not create synthetic journal files.');
    }
    $journal->record('public', 'first.png', $first);
    $journal->record('public', 'second.png', $second);
    fclose($first);
    fclose($second);
    rename($disk->path('second.png'), $disk->path('original-second.png'));
    $disk->put('second.png', 'replacement');
    expect(fn () => $journal->rollback())->toThrow(LogicException::class)
        ->and($disk->exists('first.png'))->toBeFalse()
        ->and($disk->get('second.png'))->toBe('replacement');
});

it('records the original failure when media cleanup encounters a replaced file', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    Storage::disk('public')->put('images/test.png', VoyagerTestValues::png());
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 104, 'title' => 'Failure fixture', 'body' => '<img src="/storage/images/test.png">', 'status' => 'DRAFT']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    Page::creating(static function () use ($site): void {
        $media = Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->firstOrFail();
        $path = $media->getPathRelativeToRoot();
        Storage::disk('public')->move($path, $path . '.displaced');
        Storage::disk('public')->put($path, 'synthetic replacement');
        throw new RuntimeException('synthetic original failure');
    });
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media,pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(1);
    $session = ImportSession::query()->where('source_environment', 'voyager-db')->latest('id')->firstOrFail();
    expect($session->failure_reason)->toBe('Capell\\VoyagerImporter\\Support\\VoyagerSourceRowException: import_failed (RuntimeException)')->not->toContain('synthetic original failure');
});

it('removes a newly created binary when the creation callback throws', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    $site = Site::factory()->create();
    $contents = VoyagerTestValues::png();
    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) {
        throw new LogicException('Could not create synthetic media stream.');
    }
    fwrite($stream, $contents);
    $before = Storage::disk('public')->allFiles();
    try {
        expect(fn () => StoreImportedMediaAction::run(
            $stream,
            'fixture.png',
            'sha256-' . hash('sha256', $contents),
            strlen($contents),
            $site,
            candidate: new Media,
            onCreated: static function (): void {
                throw new RuntimeException('synthetic callback failure');
            },
        ))->toThrow(RuntimeException::class, 'synthetic callback failure');
        expect(Storage::disk('public')->allFiles())->toBe($before);
    } finally {
        fclose($stream);
    }
});

it('leaves out a document and a lost picture on request, and still brings the page and its other picture', function (): void {
    // Bug caught: one link to a PDF, or one picture deleted years ago, stopped every page from coming over.
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    Storage::disk('public')->put('images/test.png', VoyagerTestValues::png());
    Storage::disk('public')->put('files/prices.pdf', "%PDF-1.4\n%synthetic\n");
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 105, 'title' => 'Prices', 'body' => '<img src="/storage/images/test.png"><a href="/storage/files/prices.pdf">Prices</a><img src="/storage/images/lost.png">', 'status' => 'DRAFT']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media,pages', '--site-id' => (string) $site->id, '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(1)
        ->and(Artisan::output())->toContain('--skip-unmapped')
        ->and(Page::query()->where('name', 'Prices')->exists())->toBeFalse();

    expect(Artisan::call('voyager-importer:import', [...$options, '--skip-unmapped' => true]))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $page = Page::query()->where('name', 'Prices')->firstOrFail();
    $content = Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->firstOrFail()->content;
    $media = Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->sole();
    expect(data_get($result, 'entities.media.created'))->toBe(1)
        ->and(data_get($result, 'entities.media.skipped'))->toBe(2)
        ->and(json_encode(data_get($result, 'unmapped_fields'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->toContain('pages:105:file left out')
        ->and($content)->toContain($media->getUrl(), '/storage/files/prices.pdf');
});

it('does not treat ordinary JSON list values as media paths', function (): void {
    $this->app->tag([FakeVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    Schema::table('pages', static function (Illuminate\Database\Schema\Blueprint $table): void {
        $table->text('hero')->nullable();
    });
    Storage::fake('public');
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN hero TEXT');
    $source->table('pages')->insert(['id' => 93, 'title' => 'Colours', 'body' => 'Content', 'status' => 'DRAFT', 'hero' => '["red","blue"]']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media,pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('pages:93:hero', '2 non-media values');
    $page = Page::query()->where('name', 'Colours')->firstOrFail();
    expect(VoyagerTestValues::decodeJson($page->getAttribute('hero')))->toBe(['red', 'blue']);
});

it('reports unresolved storage URLs in page content after rewriting known references', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    Storage::disk('public')->put('images/test.png', VoyagerTestValues::png());
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 95, 'title' => 'Unmapped media', 'body' => '<img src="/storage/images/test.png"><img data-src="https://old.example.test/storage/missing.png">', 'status' => 'DRAFT']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media,pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0);
    expect(Artisan::output())->toContain('pages:95:body', '1 unresolved media URL');
});

it('reports unresolved storage URLs in contributor JSON fields', function (): void {
    $this->app->tag([FakeVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    Schema::table('pages', static function (Illuminate\Database\Schema\Blueprint $table): void {
        $table->text('hero')->nullable();
    });
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN hero TEXT');
    $source->table('pages')->insert(['id' => 96, 'title' => 'JSON unresolved', 'body' => 'Content', 'status' => 'DRAFT', 'hero' => '{"other":"https://old.example.test/storage/missing.png"}']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0);
    expect(Artisan::output())->toContain('pages:96:hero', '1 unresolved media URL');
});

it('reports unresolved storage URLs even when JSON slashes are escaped', function (): void {
    $this->app->tag([FakeVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    Schema::table('pages', static function (Illuminate\Database\Schema\Blueprint $table): void {
        $table->text('hero')->nullable();
    });
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN hero TEXT');
    $source->table('pages')->insert(['id' => 100, 'title' => 'Escaped JSON', 'body' => 'Content', 'status' => 'DRAFT', 'hero' => '{"other":"https:\/\/old.example.test\/storage\/missing.png"}']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('pages:100:hero', '1 unresolved media URL');
});

it('brings the pictures Voyager stored with the full address of the old site', function (): void {
    // Bug caught: Voyager's editor writes full addresses, so these pictures stayed on the old server.
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    Storage::disk('public')->put('images/test.png', VoyagerTestValues::png());
    $source = VoyagerFixture::load('1.8.0');
    $source->table('pages')->insert(['id' => 106, 'title' => 'Full address', 'body' => '<img src="https://old.example.test/storage/images/test.png"><img src="https://elsewhere.example.test/storage/images/other.png">', 'status' => 'DRAFT']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    $options = ['--source-url' => 'https://Old.example.test/', '--connection' => 'voyager_fixture', '--only' => 'media,pages', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'planned.media'))->toBe(1);

    expect(Artisan::call('voyager-importer:import', [...$options, '--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--site-id' => (string) $site->id]))->toBe(0);
    $page = Page::query()->where('name', 'Full address')->firstOrFail();
    $content = Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->firstOrFail()->content;
    $media = Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->sole();
    expect($content)->toContain($media->getUrl(), 'https://elsewhere.example.test/storage/images/other.png')
        ->and($content)->not->toContain('old.example.test');
});

it('refuses a source address that is no web address', function (): void {
    VoyagerFixture::load('1.8.0');
    expect(Artisan::call('voyager-importer:import', ['--connection' => 'voyager_fixture', '--source-url' => 'old.example.test', '--only' => 'media']))->toBe(1)
        ->and(Artisan::output())->toContain('--source-url');
});

it('counts a missing default avatar as skipped in media execution', function (): void {
    Storage::fake('public');
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 97, 'name' => 'Fixture', 'email' => 'fixture@example.test', 'password' => 'synthetic', 'avatar' => 'users/default.png']);
    $site = Site::factory()->create();
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0);
    $output = Artisan::output();
    expect(data_get(json_decode($output, true, flags: JSON_THROW_ON_ERROR), 'entities.media.skipped'))->toBe(1)
        ->and($output)->toContain('users:avatar: 1 skipped');
});

it('rewrites known absolute source-host media URLs in page content', function (): void {
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    Storage::disk('public')->put('images/test.png', VoyagerTestValues::png());
    $source = VoyagerFixture::load('1.8.0');
    $source->table('settings')->insert(['id' => 98, 'key' => 'site.url', 'type' => 'text', 'value' => 'https://voyager.example.test']);
    $source->table('pages')->insert(['id' => 98, 'title' => 'Absolute media', 'body' => '<img src="https://voyager.example.test/storage/images/test.png">', 'status' => 'DRAFT']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media,pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0);
    $page = Page::query()->where('name', 'Absolute media')->firstOrFail();
    $translation = Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->firstOrFail();
    $media = Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->firstOrFail();
    expect($translation->content)->toBe('<img src="' . $media->getUrl() . '">');
});

it('rewrites known absolute source-host media URLs in JSON columns', function (): void {
    $this->app->tag([FakeVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    Schema::table('pages', static function (Illuminate\Database\Schema\Blueprint $table): void {
        $table->text('hero')->nullable();
    });
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    Storage::disk('public')->put('images/test.png', VoyagerTestValues::png());
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE pages ADD COLUMN hero TEXT');
    $source->table('settings')->insert(['id' => 98, 'key' => 'site.url', 'type' => 'text', 'value' => 'https://voyager.example.test']);
    $source->table('pages')->insert(['id' => 99, 'title' => 'Absolute JSON', 'body' => 'Content', 'status' => 'DRAFT', 'hero' => '{"image":"https://voyager.example.test/storage/images/test.png"}']);
    $site = Site::factory()->create();
    Blueprint::factory()->page()->default()->create();
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'media,pages', '--site-id' => (string) $site->id, '--json' => true]))->toBe(0);
    $page = Page::query()->where('name', 'Absolute JSON')->firstOrFail();
    $media = Media::query()->where('model_type', $site->getMorphClass())->where('model_id', $site->id)->firstOrFail();
    expect(data_get(VoyagerTestValues::decodeJson($page->getAttribute('hero')), 'image'))->toBe($media->getUrl());
});
