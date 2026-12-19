<?php

declare(strict_types=1);

use Capell\MigrationAssistant\Actions\RegisterDatabaseSourceLabelAction;
use Capell\MigrationAssistant\Contracts\DatabaseImportSessionExecutor;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\ImportSessionExecutorRegistry;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Tests\Fixtures\MappedVoyagerContributor;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerTestValues;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\Permission\Models\Permission;

uses(UsesIsolatedMigrationDatabase::class);

it('executes a selected setting and skips it on a second import without exposing the value', function (): void {
    VoyagerFixture::load('1.8.0');
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'settings', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $first = Artisan::output();
    expect($first)->not->toContain('synthetic-secret-value');
    $data = json_decode($first, true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($data, 'entities.settings.created'))->toBe(1);
    $session = ImportSession::query()->where('uuid', VoyagerTestValues::sessionUuid($data))->firstOrFail();
    expect(app(ImportSessionExecutorRegistry::class)->executorFor($session))->toBeInstanceOf(DatabaseImportSessionExecutor::class);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    expect(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.settings.skipped'))->toBe(1)
        ->and(Artisan::output())->not->toContain('synthetic-secret-value');
});

it('imports users and additive role permissions without exposing password hashes', function (): void {
    Schema::table('users', static function (Blueprint $table): void {
        $table->string('avatar')->nullable();
    });
    $db = VoyagerFixture::load('1.8.0');
    $hash = password_hash('synthetic-password', PASSWORD_BCRYPT);
    $db->table('users')->insert(['id' => 82591, 'name' => 'Fixture User', 'email' => 'fixture-82591@example.test', 'password' => $hash, 'role_id' => 818, 'avatar' => 'avatars/example.png']);
    $db->table('roles')->insert(['id' => 818, 'name' => 'fixture-editor']);
    $db->table('permissions')->insert(['id' => 912, 'key' => 'fixture_edit']);
    $db->table('permission_role')->insert(['role_id' => 818, 'permission_id' => 912]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'users,roles', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(Artisan::output())->not->toContain($hash);
    $user = User::query()->where('email', 'fixture-82591@example.test')->firstOrFail();
    expect($user->getRawOriginal('password'))->toBe($hash)
        ->and($user->getAttribute('avatar'))->toBe('avatars/example.png')
        ->and($user->hasRole('fixture-editor'))->toBeTrue()
        ->and($user->hasPermissionTo('fixture_edit'))->toBeTrue();
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(data_get($result, 'entities.users.skipped'))->toBe(1)
        ->and(data_get($result, 'entities.roles.skipped'))->toBe(1);
});

it('reports that quiet user imports do not create activity-log entries', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 114, 'name' => 'Fixture', 'email' => 'activity@example.test', 'password' => 'synthetic']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'activity', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'users', '--json' => true]))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'warnings'))->toContain('Activity-log entries are not written for quietly imported users or translations.');
});

it('resumes a validated session with its saved source and selection', function (): void {
    VoyagerFixture::load('1.8.0');
    resolve(RegisterDatabaseSourceLabelAction::class)->handle('fixture', 'voyager_fixture', false, false);
    $session = ImportSession::query()->create([
        'source_environment' => 'voyager-db',
        'kind' => ImportSessionKind::SiteImport,
        'status' => ImportSessionStatus::Validated,
        'manifest' => DatabaseSourceManifest::preview('voyager_fixture', ['settings'], 'fixture')->toArray(),
        'resolution_map' => ['only' => ['settings']],
    ]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--session' => $session->uuid, '--json' => true]))->toBe(0);
    expect($session->refresh()->status)->toBe(ImportSessionStatus::Completed)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'session'))->toBe($session->uuid);
});

it('preserves supported setting values by type and refuses unknown types', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->table('settings')->insert([
        ['id' => 2, 'key' => 'fixture.check', 'type' => 'checkbox', 'value' => '1'],
        ['id' => 3, 'key' => 'fixture.file', 'type' => 'file', 'value' => '[{"download_link":"docs/file.pdf","original_name":"file.pdf"}]'],
        ['id' => 4, 'key' => 'fixture.radio', 'type' => 'radio_btn', 'value' => 'large'],
    ]);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'settings', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $settings = SettingsProperty::query()->where('group', 'fixture')->pluck('payload', 'name');
    expect(VoyagerTestValues::decodeJson($settings['check']))->toBeTrue()
        ->and(VoyagerTestValues::decodeJson($settings['file']))->toBe([['download_link' => 'docs/file.pdf', 'original_name' => 'file.pdf']])
        ->and(VoyagerTestValues::decodeJson($settings['radio']))->toBe('large');
    $db->table('settings')->insert(['id' => 5, 'key' => 'fixture.unknown', 'type' => 'unknown', 'value' => 'x']);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(1)
        ->and(SettingsProperty::query()->where('group', 'fixture')->where('name', 'unknown')->exists())->toBeFalse();
});

it('refuses grouped permissions until their groups can be preserved', function (): void {
    $db = VoyagerFixture::load('lsp-fork');
    $db->statement('ALTER TABLE permissions ADD COLUMN permission_group_id TEXT');
    $db->table('permission_groups')->insert(['id' => 1, 'name' => 'Fixture group']);
    $db->table('permissions')->insert(['id' => 1, 'key' => 'fixture_grouped', 'permission_group_id' => 1]);
    $db->table('roles')->insert(['id' => 1, 'name' => 'fixture-group-role']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'roles', '--json' => true]))->toBe(1)
        ->and(Permission::query()->where('name', 'fixture_grouped')->exists())->toBeFalse();
});

it('imports the remaining common Voyager setting type names', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    foreach (['text', 'rich_text', 'image', 'code', 'select', 'radio', 'checkbox'] as $index => $type) {
        $db->table('settings')->insert(['id' => $index + 2, 'key' => 'types.' . $type, 'type' => $type, 'value' => $type === 'checkbox' ? '0' : 'example']);
    }
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'settings', '--json' => true]))->toBe(0);
    $settings = SettingsProperty::query()->where('group', 'types')->pluck('payload', 'name');
    expect($settings)->toHaveCount(7)->and(VoyagerTestValues::decodeJson($settings['checkbox']))->toBeFalse();
});

it('imports a user without the avatar when the destination cannot store it', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->table('users')->insert(['id' => 82592, 'name' => 'Fixture', 'email' => 'fixture-82592@example.test', 'password' => password_hash('synthetic', PASSWORD_BCRYPT), 'avatar' => 'avatars/fixture.png']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'users', '--json' => true]))->toBe(0)
        ->and(User::query()->where('email', 'fixture-82592@example.test')->exists())->toBeTrue();
});

it('does not resume completed sessions or accept changed options during resume', function (): void {
    VoyagerFixture::load('1.8.0');
    $session = ImportSession::query()->create([
        'source_environment' => 'voyager-db',
        'kind' => ImportSessionKind::SiteImport,
        'status' => ImportSessionStatus::Completed,
        'manifest' => DatabaseSourceManifest::preview('voyager_fixture', ['settings'], 'fixture')->toArray(),
        'resolution_map' => ['only' => ['settings']],
    ]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--session' => $session->uuid, '--json' => true]))->toBe(1)
        ->and($session->refresh()->status)->toBe(ImportSessionStatus::Completed)
        ->and(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--session' => $session->uuid, '--only' => 'settings']))->toBe(1)
        ->and(SettingsProperty::query()->where('group', 'admin')->where('name', 'google_oauth_token')->exists())->toBeFalse();
});

it('refuses to resume a session with a different source label', function (): void {
    VoyagerFixture::load('1.8.0');
    resolve(RegisterDatabaseSourceLabelAction::class)->handle('fixture', 'voyager_fixture', false, false);
    $session = ImportSession::query()->create([
        'source_environment' => 'voyager-db', 'kind' => ImportSessionKind::SiteImport, 'status' => ImportSessionStatus::Validated,
        'manifest' => DatabaseSourceManifest::preview('voyager_fixture', ['settings'], 'fixture')->toArray(), 'resolution_map' => ['only' => ['settings']],
    ]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'other', '--session' => $session->uuid]))->toBe(1)
        ->and($session->refresh()->status)->toBe(ImportSessionStatus::Validated);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'fixture', '--session' => $session->uuid]))->toBe(0);
});

it('tells the operator to repeat preview when an in-flight session lacks a source label', function (): void {
    VoyagerFixture::load('1.8.0');
    $manifest = DatabaseSourceManifest::preview('voyager_fixture', ['settings'], 'fixture')->toArray();
    unset($manifest['source_label']);
    $session = ImportSession::query()->create(['source_environment' => 'voyager-db', 'kind' => ImportSessionKind::SiteImport,
        'status' => ImportSessionStatus::Validated, 'manifest' => $manifest, 'resolution_map' => ['only' => ['settings']]]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--no-interaction' => true, '--connection' => 'voyager_fixture', '--source-label' => 'fixture', '--session' => $session->uuid]))->toBe(1)
        ->and(Artisan::output())->toContain('Re-run preview with --source-label');
});

it('uses contributor settings mappings for source-key imports', function (): void {
    $this->app->tag([MappedVoyagerContributor::class], VoyagerContributorRegistry::TAG);
    $source = VoyagerFixture::load('1.8.0');
    $source->table('settings')->insert(['id' => 2, 'key' => 'site.colour', 'value' => 'blue', 'type' => 'text', 'group' => 'site']);
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'settings', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $setting = SettingsProperty::query()->where('group', 'design')->where('name', 'accent')->firstOrFail();
    expect(VoyagerTestValues::decodeJson($setting->getAttribute('payload')))->toBe('blue');
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0)
        ->and(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'entities.settings.skipped'))->toBe(2);
});

it('does not reuse source keys when an alias points to another database', function (): void {
    $first = tempnam(sys_get_temp_dir(), 'voyager-a-');
    $second = tempnam(sys_get_temp_dir(), 'voyager-b-');
    if ($first === false || $second === false) {
        throw new LogicException('Cannot create synthetic databases.');
    }
    try {
        foreach ([[$first, 'alpha.value', 'first'], [$second, 'bravo.value', 'second']] as [$file, $key, $value]) {
            config(['database.connections.voyager_repoint' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
            DB::purge('voyager_repoint');
            $db = DB::connection('voyager_repoint');
            $db->statement('CREATE TABLE settings (id INTEGER, key TEXT, value TEXT, type TEXT)');
            $db->table('settings')->insert(['id' => 1, 'key' => $key, 'value' => $value, 'type' => 'text']);
            expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => $file === $first ? 'fixture-a' : 'fixture-b', '--no-interaction' => true, '--connection' => 'voyager_repoint', '--only' => 'settings', '--json' => true]))->toBe(0);
        }
        expect(VoyagerTestValues::decodeJson(SettingsProperty::query()->where('group', 'alpha')->where('name', 'value')->firstOrFail()->getAttribute('payload')))->toBe('first')
            ->and(VoyagerTestValues::decodeJson(SettingsProperty::query()->where('group', 'bravo')->where('name', 'value')->firstOrFail()->getAttribute('payload')))->toBe('second');
    } finally {
        DB::purge('voyager_repoint');
        unlink($first);
        unlink($second);
    }
});

it('keeps users from the first database unchanged when an alias is repointed', function (): void {
    $first = tempnam(sys_get_temp_dir(), 'voyager-user-a-');
    $second = tempnam(sys_get_temp_dir(), 'voyager-user-b-');
    if ($first === false || $second === false) {
        throw new LogicException('Cannot create synthetic databases.');
    }
    try {
        foreach ([[$first, 'first@example.test', 'First', 'first-hash'], [$second, 'second@example.test', 'Second', 'second-hash']] as [$file, $email, $name, $password]) {
            config(['database.connections.voyager_repoint' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
            DB::purge('voyager_repoint');
            $db = DB::connection('voyager_repoint');
            $db->statement('CREATE TABLE users (id INTEGER, email TEXT, name TEXT, password TEXT)');
            $db->table('users')->insert(['id' => 1, 'email' => $email, 'name' => $name, 'password' => $password]);
            expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => $file === $first ? 'fixture-a' : 'fixture-b', '--no-interaction' => true, '--connection' => 'voyager_repoint', '--only' => 'users', '--json' => true]))->toBe(0);
        }
        $user = User::query()->where('email', 'first@example.test')->firstOrFail();
        expect($user->name)->toBe('First')->and($user->getRawOriginal('password'))->toBe('first-hash')
            ->and(User::query()->where('email', 'second@example.test')->exists())->toBeTrue();
    } finally {
        DB::purge('voyager_repoint');
        unlink($first);
        unlink($second);
    }
});

it('requires a separate named connection for execution', function (): void {
    $default = DB::getDefaultConnection();
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--only' => 'users', '--json' => true]))->toBe(1)
        ->and(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => $default, '--only' => 'users', '--json' => true]))->toBe(1)
        ->and(fn () => DatabaseSourceManifest::preview($default, ['users'], 'fixture'))->toThrow(InvalidArgumentException::class);
});

it('allocates a new destination user ID when the source ID already exists', function (): void {
    $existing = User::factory()->create(['id' => 1, 'email' => 'existing@example.test', 'name' => 'Existing']);
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 1, 'name' => 'Imported', 'email' => 'imported@example.test', 'password' => password_hash('synthetic', PASSWORD_BCRYPT)]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'users', '--json' => true]))->toBe(0);
    $imported = User::query()->where('email', 'imported@example.test')->firstOrFail();
    expect($imported->id)->not->toBe($existing->id)->and($existing->refresh()->name)->toBe('Existing');
});

it('preserves verified dates and reports source user fields that are not imported', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->statement('ALTER TABLE users ADD COLUMN email_verified_at TEXT');
    $source->table('users')->insert(['id' => 92, 'name' => 'Fixture', 'email' => 'mapped-fields@example.test', 'password' => 'synthetic-hash', 'role_id' => 4, 'settings' => 'synthetic-private-value', 'email_verified_at' => '2020-01-01 12:00:00']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'users', '--json' => true]))->toBe(0);
    $output = Artisan::output();
    $user = User::query()->where('email', 'mapped-fields@example.test')->firstOrFail();
    expect($user->getRawOriginal('email_verified_at'))->toBe('2020-01-01 12:00:00')
        ->and($output)->toContain('users:92:settings', 'users:92:role_id')->not->toContain('synthetic-private-value');
});

it('skips a missing Voyager default avatar and reports the field', function (): void {
    Storage::fake('public');
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 93, 'name' => 'Fixture', 'email' => 'missing-avatar@example.test', 'password' => 'synthetic-hash', 'avatar' => 'users/default.png']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'users', '--json' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('users:93:avatar')
        ->and(User::query()->where('email', 'missing-avatar@example.test')->exists())->toBeTrue();
});

it('reports image and file settings that still contain Voyager paths', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('settings')->insert([
        ['id' => 95, 'key' => 'site.fixture_image', 'type' => 'image', 'value' => 'synthetic/path.png'],
        ['id' => 96, 'key' => 'site.fixture_file', 'type' => 'file', 'value' => 'synthetic/file.pdf'],
    ]);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'settings', '--json' => true]))->toBe(0);
    expect(Artisan::output())->toContain('settings:95:value', 'settings:96:value')->not->toContain('synthetic/path.png')->not->toContain('synthetic/file.pdf');
});

it('identifies the source user row when a required email is missing without printing its values', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('users')->insert(['id' => 101, 'name' => 'synthetic-private-name', 'password' => 'synthetic-private-hash']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'users', '--json' => true]))->toBe(1);
    expect(Artisan::output())->toContain('users', '101')->not->toContain('synthetic-private-name')->not->toContain('synthetic-private-hash');
});

it('reports a source user without an email column without accessing a missing array key', function (): void {
    config(['database.connections.voyager_no_email' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $source = DB::connection('voyager_no_email');
    $source->statement('CREATE TABLE users (id INTEGER, name TEXT, password TEXT)');
    $source->table('users')->insert(['id' => 103, 'name' => 'Fixture', 'password' => 'synthetic']);
    expect(Artisan::call('voyager-importer:import', ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_no_email', '--only' => 'users', '--json' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('users', '103');
});
