<?php

declare(strict_types=1);

use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\DatabaseSourceIdentity;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(UsesIsolatedMigrationDatabase::class);

it('requires a source label even when execution is forced', function (): void {
    VoyagerFixture::load('1.8.0');
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'users']))->toBe(1)
        ->and(ImportSession::query()->where('source_environment', 'voyager-db')->count())->toBe(0);
});

it('does not overwrite a mapped user when the source email changes', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 1, 'name' => 'First', 'email' => 'first@example.test', 'password' => 'synthetic-first-hash']);
    $options = ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $source->table('users')->where('id', 1)->update(['email' => 'other@example.test', 'password' => 'synthetic-second-hash']);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($output, 'entities.users.conflict'))->toBe(1)
        ->and(User::query()->where('email', 'first@example.test')->firstOrFail()->getRawOriginal('password'))->toBe('synthetic-first-hash');
});

it('refuses even a case-only source email change on a mapped user', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 1, 'name' => 'Fixture', 'email' => 'first@example.test', 'password' => 'synthetic']);
    $options = ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $source->table('users')->where('id', 1)->update(['email' => 'FIRST@example.test']);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.users.conflict'))->toBe(1)
        ->and(User::query()->where('email', 'first@example.test')->exists())->toBeTrue();
});

it('separates different dumps restored into the same source database by label', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 1, 'name' => 'First', 'email' => 'first-dump@example.test', 'password' => 'synthetic-first']);
    $options = ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'users', '--json' => true];
    expect(Artisan::call('voyager-importer:import', [...$options, '--source-label' => 'dump-a']))->toBe(0);
    $session = ImportSession::query()->where('source_environment', 'voyager-db')->firstOrFail();
    expect(data_get($session->manifest, 'source_label'))->toBe('dump-a')
        ->and(DB::table('import_source_keys')->where('source_environment', 'voyager-db')->whereNull('source_identity')->exists())->toBeFalse();
    $source->table('users')->where('id', 1)->update(['name' => 'Second', 'email' => 'second-dump@example.test', 'password' => 'synthetic-second']);
    expect(Artisan::call('voyager-importer:import', [...$options, '--source-label' => 'dump-b', '--new-source' => true]))->toBe(0)
        ->and(User::query()->where('email', 'first-dump@example.test')->firstOrFail()->name)->toBe('First')
        ->and(User::query()->where('email', 'second-dump@example.test')->exists())->toBeTrue();
});

it('requires an explicit override before reusing an endpoint for another source label', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 1, 'name' => 'First', 'email' => 'first@example.test', 'password' => 'synthetic']);
    $options = ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'users'];
    expect(Artisan::call('voyager-importer:import', [...$options, '--source-label' => 'first']))->toBe(0);
    $source->table('users')->where('id', 1)->update(['name' => 'Second', 'email' => 'second@example.test']);
    expect(Artisan::call('voyager-importer:import', [...$options, '--source-label' => 'second']))->toBe(1)
        ->and(Artisan::call('voyager-importer:import', [...$options, '--source-label' => 'second', '--new-source' => true]))->toBe(0);
    expect(Artisan::call('voyager-importer:import', [...$options, '--source-label' => 'second']))->toBe(0);
});

it('requires explicit repointing and retains source keys when a label moves databases', function (): void {
    $first = tempnam(sys_get_temp_dir(), 'source-a-');
    $second = tempnam(sys_get_temp_dir(), 'source-b-');
    if ($first === false || $second === false) {
        throw new LogicException('Unable to create synthetic databases.');
    }
    $options = ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'moving_source', '--source-label' => 'stable-label', '--only' => 'users', '--json' => true];
    try {
        foreach ([[$first, 'First'], [$second, 'Changed']] as [$file, $name]) {
            config(['database.connections.moving_source' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
            DB::purge('moving_source');
            $db = DB::connection('moving_source');
            $db->statement('CREATE TABLE users (id INTEGER, name TEXT, email TEXT, password TEXT)');
            $db->table('users')->insert(['id' => 1, 'name' => $name, 'email' => 'fixture@example.test', 'password' => 'synthetic']);
            if ($file === $first) {
                expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
            }
        }
        expect(Artisan::call('voyager-importer:import', $options))->toBe(1)
            ->and(User::query()->where('email', 'fixture@example.test')->firstOrFail()->name)->toBe('First');
        expect(Artisan::call('voyager-importer:import', [...$options, '--repoint-source' => true]))->toBe(0)
            ->and(User::query()->where('email', 'fixture@example.test')->count())->toBe(1)
            ->and(User::query()->where('email', 'fixture@example.test')->firstOrFail()->name)->toBe('Changed');
    } finally {
        DB::purge('moving_source');
        unlink($first);
        unlink($second);
    }
});

it('includes the source label in the identity and normalises host and default port', function (): void {
    config(['database.connections.synthetic_a' => ['driver' => 'mysql', 'host' => 'DB.EXAMPLE.TEST', 'database' => 'fixture', 'prefix' => ''], 'database.connections.synthetic_b' => ['driver' => 'mysql', 'host' => 'db.example.test', 'port' => '3306', 'database' => 'fixture', 'prefix' => '']]);
    $one = DatabaseSourceIdentity::forConnection('synthetic_a', 'source-a');
    expect($one)->toBe(DatabaseSourceIdentity::forConnection('synthetic_b', 'source-a'))
        ->and($one)->not->toBe(DatabaseSourceIdentity::forConnection('synthetic_b', 'source-b'));
});

it('rejects an alias pointing at the destination database', function (): void {
    $default = DB::getDefaultConnection();
    $file = tempnam(sys_get_temp_dir(), 'destination-');
    if ($file === false) {
        throw new LogicException('Could not create synthetic database.');
    }
    try {
        $config = ['driver' => 'sqlite', 'database' => $file, 'prefix' => ''];
        config(['database.connections.destination_fixture' => $config, 'database.connections.destination_alias' => $config]);
        DB::setDefaultConnection('destination_fixture');
        DB::connection('destination_alias')->statement('CREATE TABLE users (id INTEGER)');
        expect(fn () => DatabaseSourceManifest::preview('destination_alias', ['users'], 'source-a'))->toThrow(InvalidArgumentException::class);
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('destination_fixture');
        DB::purge('destination_alias');
        unlink($file);
    }
});

it('rejects different connection configurations that resolve to the same sqlite database', function (): void {
    $default = DB::getDefaultConnection();
    $file = tempnam(sys_get_temp_dir(), 'actual-target-');
    if ($file === false) {
        throw new LogicException('Cannot create a synthetic database.');
    }
    try {
        config(['database.connections.reported_target' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.reported_source' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::connection('reported_target')->setPdo(new PDO('sqlite:' . $file));
        DB::connection('reported_source')->setPdo(new PDO('sqlite:' . $file));
        DB::connection('reported_source')->statement('CREATE TABLE fixture (id INTEGER)');
        DB::setDefaultConnection('reported_target');
        expect(fn () => DatabaseSourceManifest::preview('reported_source', ['fixture'], 'source-a'))->toThrow(InvalidArgumentException::class);
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('reported_source');
        DB::purge('reported_target');
        unlink($file);
    }
});

it('refuses legacy source provenance even after the connection is renamed', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 1, 'name' => 'Fixture', 'email' => 'legacy@example.test', 'password' => 'synthetic']);
    ImportSession::query()->create(['kind' => ImportSessionKind::SiteImport, 'source_environment' => 'voyager-db', 'manifest' => ['type' => 'database', 'connection' => 'old-alias', 'tables' => ['users']]]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users']))->toBe(1)
        ->and(User::query()->where('email', 'legacy@example.test')->exists())->toBeFalse();
});

it('refuses earlier labelled sessions whose source keys used the physical endpoint', function (): void {
    VoyagerFixture::load('1.8.0');
    $manifest = DatabaseSourceManifest::preview('voyager_fixture', ['settings'], 'source-a')->toArray();
    $manifest['source_identity'] = DatabaseSourceIdentity::forConnection('voyager_fixture', 'source-a');
    ImportSession::query()->create(['kind' => ImportSessionKind::SiteImport, 'source_environment' => 'voyager-db', 'manifest' => $manifest]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'settings']))->toBe(1);
});

it('refuses orphaned legacy source keys without relying on an alias', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 3, 'name' => 'Fixture', 'email' => 'orphan@example.test', 'password' => 'synthetic']);
    DB::table('import_source_keys')->insert(['site_scope' => 'global', 'source_environment' => 'voyager-db', 'entity_type' => 'user', 'source_key_hash' => hash('sha256', 'unrelated-old-alias:999'), 'target_class' => User::class, 'target_id' => '1', 'source_checksum' => str_repeat('a', 64), 'target_checksum' => str_repeat('b', 64), 'created_at' => now(), 'updated_at' => now()]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users']))->toBe(1)
        ->and(User::query()->where('email', 'orphan@example.test')->exists())->toBeFalse();
});

it('does not block a global import because another site has legacy provenance', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 15, 'name' => 'Fixture', 'email' => 'scoped@example.test', 'password' => 'synthetic']);
    ImportSession::query()->create(['kind' => ImportSessionKind::SiteImport, 'source_environment' => 'voyager-db', 'target_type' => 'site', 'target_id' => 999, 'manifest' => ['type' => 'database']]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'scoped', '--only' => 'users']))->toBe(0)
        ->and(User::query()->where('email', 'scoped@example.test')->exists())->toBeTrue();
});

it('reports case-insensitive destination email collisions without modifying users', function (): void {
    $existing = User::factory()->create(['email' => 'Dupe@example.test']);
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 1, 'name' => 'Fixture', 'email' => 'dupe@example.test', 'password' => 'synthetic']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users', '--json' => true]))->toBe(0);
    expect(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.users.conflict'))->toBe(1)
        ->and($existing->refresh()->email)->toBe('Dupe@example.test');
});

it('detects case-insensitive non-ASCII email collisions', function (): void {
    // SQLite compares text byte for byte, so it needs a collation that folds the case of the accented letter. MariaDB's
    // utf8mb4 column collation already treats the two addresses as equal under the unique email index.
    if (DB::connection()->getDriverName() === 'sqlite') {
        $pdo = DB::connection()->getPdo();
        if (! $pdo->sqliteCreateCollation('synthetic_unicode_email', static fn (string $a, string $b): int => strcmp(mb_strtolower($a), mb_strtolower($b)))) {
            throw new LogicException('Could not create synthetic collation.');
        }
        DB::statement('CREATE UNIQUE INDEX synthetic_unicode_email_unique ON users(email COLLATE synthetic_unicode_email)');
    }
    User::factory()->create(['email' => 'Émile@example.test']);
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 1, 'name' => 'Fixture', 'email' => 'émile@example.test', 'password' => 'synthetic']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users', '--json' => true]))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.users.conflict'))->toBe(1);
});

it('fails the import on a unique violation that is not about the email', function (): void {
    User::factory()->create(['name' => 'Fixture', 'email' => 'existing-unique@example.test']);
    DB::statement('CREATE UNIQUE INDEX synthetic_users_name_unique ON users(name)');
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 7, 'name' => 'Fixture', 'email' => 'fixture@example.test', 'password' => 'synthetic']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users', '--json' => true]))->toBe(1)
        ->and(User::query()->where('email', 'fixture@example.test')->exists())->toBeFalse();
});

it('refuses a source user whose email differs only in case from an existing user', function (): void {
    User::factory()->create(['email' => 'Indexed@example.test']);
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 8, 'name' => 'Fixture', 'email' => 'indexed@example.test', 'password' => 'synthetic']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users', '--json' => true]))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.users.conflict'))->toBe(1)
        ->and(User::query()->whereRaw('LOWER(email) = ?', ['indexed@example.test'])->count())->toBe(1);
});

it('records collation-style email uniqueness violations as conflicts', function (): void {
    // SQLite needs a collation that folds the accent; MariaDB's utf8mb4 column collation folds it already.
    if (DB::connection()->getDriverName() === 'sqlite') {
        $pdo = DB::connection()->getPdo();
        if (! $pdo->sqliteCreateCollation('synthetic_email', static fn (string $a, string $b): int => strcmp(str_replace('é', 'e', mb_strtolower($a)), str_replace('é', 'e', mb_strtolower($b))))) {
            throw new LogicException('Could not create synthetic collation.');
        }
        DB::statement('CREATE UNIQUE INDEX synthetic_email_unique ON users(email COLLATE synthetic_email)');
    }
    User::factory()->create(['email' => 'emile@example.test']);
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 9, 'name' => 'Fixture', 'email' => 'émile@example.test', 'password' => 'synthetic']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users', '--json' => true]))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.users.conflict'))->toBe(1);
});

it('refuses an update if another user has the same email with different casing', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 1, 'name' => 'Original', 'email' => 'fixture@example.test', 'password' => 'synthetic']);
    $options = ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    // MariaDB's default email collation is case-insensitive, so the other-casing user could not exist there. Compare
    // emails byte for byte, as SQLite does, so the importer's own refusal is what both databases exercise.
    if (DB::connection()->getDriverName() !== 'sqlite') {
        DB::statement('ALTER TABLE users MODIFY email VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
    }
    User::factory()->create(['email' => 'FIXTURE@example.test']);
    $source->table('users')->where('id', 1)->update(['name' => 'Changed']);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    expect(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.users.conflict'))->toBe(1)
        ->and(User::query()->where('email', 'fixture@example.test')->firstOrFail()->name)->toBe('Original');
});

it('refuses invalid execution selections before creating a session', function (): void {
    VoyagerFixture::load('1.8.0');
    $base = ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a'];
    foreach ([[], ['--only' => 'users,pages', '--site-id' => '1'], ['--only' => 'users', '--actor-id' => '0']] as $options) {
        expect(Artisan::call('voyager-importer:import', [...$base, ...$options]))->toBe(1);
    }
    expect(ImportSession::query()->where('source_environment', 'voyager-db')->count())->toBe(0);
});

it('requires force for unattended execution in every environment', function (): void {
    VoyagerFixture::load('1.8.0');
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users']))->toBe(1)
        ->and(ImportSession::query()->where('source_environment', 'voyager-db')->count())->toBe(0);
});

it('requires force for interactive production aliases', function (string $environment): void {
    VoyagerFixture::load('1.8.0');
    $this->app->instance('env', $environment);
    $this->artisan('voyager-importer:import', ['--execute' => true, '--connection' => 'voyager_fixture', '--source-label' => 'source-a', '--only' => 'users'])
        ->expectsOutput('Production and non-interactive imports require --force.')->assertExitCode(1);
    expect(ImportSession::query()->where('source_environment', 'voyager-db')->count())->toBe(0);
})->with(['production', 'prod', 'live']);
