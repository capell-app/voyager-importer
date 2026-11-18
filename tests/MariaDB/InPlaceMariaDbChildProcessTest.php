<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\MariaDB;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Actions\BuildDedicatedImportConfigurationAction;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbEnvironment;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbFixture;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Override;
use Symfony\Component\Process\Process;

/**
 * The dedicated import as an operator runs it: the ordinary application launches a child Laravel process that boots
 * from a private configuration cache holding only the restricted profiles, with the writer as its default before any
 * provider runs. Preview, execute, an unchanged rerun and the rollback each run in their own child.
 */
final class InPlaceMariaDbChildProcessTest extends InPlaceMariaDbTestCase
{
    private const array BOOKKEEPING = ['import_sessions', 'import_source_keys', 'database_source_labels', 'import_rollback_reports', 'import_rollback_audits'];

    private const array SOURCES = ['pages', 'translations', 'settings', 'users'];

    private Connection $admin;

    private InPlaceMariaDbEnvironment $environment;

    private int $siteId;

    private int $actorId;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('pages', static function (TableBlueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title');
            $table->text('body')->nullable();
            $table->string('status');
        });
        Schema::create('translations', static function (TableBlueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('table_name');
            $table->string('column_name');
            $table->unsignedInteger('foreign_key');
            $table->string('locale');
            $table->text('value');
            $table->timestamps();
        });
        ['admin' => $this->admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $this->admin->table('pages')->insert([
            ['id' => 41, 'title' => 'About the plates', 'body' => '<p>Road legal plates.</p>', 'status' => 'ACTIVE'],
            ['id' => 42, 'title' => 'Delivery', 'body' => '<p>Next-day delivery.</p>', 'status' => 'INACTIVE'],
        ]);
        $this->admin->table('translations')->insert([
            ['id' => 1, 'table_name' => 'pages', 'column_name' => 'title', 'foreign_key' => 41, 'locale' => 'fr_FR', 'value' => 'Les plaques', 'created_at' => null, 'updated_at' => null],
        ]);

        $site = Site::factory()->for(Language::factory()->default())->create();
        Language::factory()->create(['code' => 'fr']);
        Blueprint::factory()->page()->default()->create();
        Layout::factory()->create(['site_id' => $site->getKey(), 'default' => true]);
        $this->siteId = InPlaceMariaDbFixture::key($site);
        $this->actorId = InPlaceMariaDbFixture::key($actor);
        $this->environment = InPlaceMariaDbFixture::environment();
        foreach (array_unique(array_map(static fn (string $class): string => (new $class)->getTable(), [Page::class, Translation::class, PageUrl::class, ContentGraphEdge::class])) as $table) {
            $this->admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $this->environment->database, $table, $this->environment->writerAccountLiteral()));
        }

        $this->admin->statement(sprintf('REVOKE INSERT, UPDATE, DELETE ON `%s`.`capell_settings` FROM %s', $this->environment->database, $this->environment->writerAccountLiteral()));

        // The parent is the ordinary application: its default stays the administrative connection, and it names the
        // three restricted profiles the launcher may hand to a child.
        config([
            'database.connections.inplace_inspector' => [...(array) config('database.connections.inplace_admin'), 'username' => $this->environment->inspectorUsername, 'password' => $this->environment->inspectorPassword],
            'voyager-importer.in_place.inspector_connection' => 'inplace_inspector',
            'migration-assistant.dedicated_process.entry' => dirname(__DIR__) . '/Fixtures/dedicated-artisan.php',
            'voyager-importer-testing.child' => ['base_path' => base_path(), 'providers' => array_keys(app()->getLoadedProviders())],
        ]);
    }

    public function test_an_operator_launched_child_previews_imports_reruns_and_rolls_back_through_only_the_restricted_profiles(): void
    {
        $sourceBefore = $this->rows(self::SOURCES);
        $before = $this->checksums();
        $bookkeeping = array_map(TableName::resolve(...), self::BOOKKEEPING);
        $options = ['--in-place' => true, '--dedicated' => true, '--only' => 'pages,translations', '--site-id' => (string) $this->siteId, '--locale-map' => 'fr_FR=fr', '--source-label' => 'voyager-same-database', '--actor-id' => (string) $this->actorId, '--json' => true];

        [$exit, $preview] = $this->launch('voyager-importer:import', $options);
        $this->assertSame(0, $exit, json_encode($preview, JSON_THROW_ON_ERROR));
        $this->assertSame($before, $this->checksums(), 'A preview child writes nothing.');
        $this->assertSame(['users' => 1, 'settings' => 1, 'pages' => 2, 'translations' => 1], data_get($preview, 'planned'));

        [$exit, $executed] = $this->launch('voyager-importer:import', [...$options, '--execute' => true, '--force' => true, '--write-plan-digest' => self::text(data_get($preview, 'write_plan_digest'))]);
        $this->assertSame(0, $exit, json_encode($executed, JSON_THROW_ON_ERROR));
        $this->assertSame(2, data_get($executed, 'entities.pages.created'));
        $this->assertSame(1, data_get($executed, 'entities.translations.created'));
        $afterImport = $this->checksums();

        // Disjoint writes from the child: only planned destinations and the import's own evidence changed.
        $planned = array_values(array_unique(array_map(self::text(...), array_values((array) data_get($preview, 'write_plan.targets')))));
        $changed = array_keys(array_diff_assoc($afterImport, $before));
        $this->assertNotSame([], $changed);
        $this->assertSame([], array_values(array_diff($changed, $planned, $bookkeeping)));
        $this->assertSame($sourceBefore, $this->rows(self::SOURCES));

        [, $again] = $this->launch('voyager-importer:import', $options);
        [$exit, $rerun] = $this->launch('voyager-importer:import', [...$options, '--execute' => true, '--force' => true, '--write-plan-digest' => self::text(data_get($again, 'write_plan_digest'))]);
        $this->assertSame(0, $exit);
        $this->assertSame(2, data_get($rerun, 'entities.pages.skipped'));
        $this->assertSame(0, data_get($rerun, 'entities.pages.created'));

        // The ordinary application cannot roll a dedicated import back itself: it is refused and changes nothing.
        // A refusal may record its own audit evidence, so only the destination and source tables are compared.
        $beforeRefusal = array_diff_key($this->checksums(), array_flip($bookkeeping));
        try {
            $refusedExit = Artisan::call('migration-assistant:rollback-execute', ['session' => self::text(data_get($executed, 'session')), '--actor' => (string) $this->actorId, '--json' => true]);
        } catch (ImportRefusedException) {
            $refusedExit = 1;
        }

        $this->assertNotSame(0, $refusedExit);
        $this->assertSame($beforeRefusal, array_diff_key($this->checksums(), array_flip($bookkeeping)));

        // The rollback of a dedicated import runs in its own child, limited to the profiles the import recorded.
        [$exit, $rolledBack] = $this->launch('migration-assistant:rollback-execute', ['session' => self::text(data_get($executed, 'session')), '--dedicated' => true, '--actor' => (string) $this->actorId, '--json' => true]);
        $this->assertSame(0, $exit, json_encode($rolledBack, JSON_THROW_ON_ERROR));
        $this->assertSame([], data_get($rolledBack, 'skipped'));
        $this->assertSame(array_diff_key($before, array_flip($bookkeeping)), array_diff_key($this->checksums(), array_flip($bookkeeping)));
        $this->assertSame($sourceBefore, $this->rows(self::SOURCES));

        // No child left its private configuration cache, which held the restricted credentials, behind.
        $this->assertSame([], File::glob(storage_path('framework/dedicated-imports/*')));
    }

    public function test_a_child_whose_default_is_not_the_writer_is_refused_before_any_write(): void
    {
        $configuration = $this->childConfiguration();
        $configuration['database'] = [...self::section($configuration, 'database'), 'default' => 'inplace_reader'];

        $this->assertRefusedWithoutWrites($configuration, []);
    }

    public function test_a_child_given_an_ambient_administrative_credential_is_refused_before_any_write(): void
    {
        $this->assertRefusedWithoutWrites($this->childConfiguration(), ['DB_PASSWORD' => $this->environment->adminPassword]);
    }

    public function test_a_child_booted_from_a_cache_holding_the_administrative_connection_is_refused_before_any_write(): void
    {
        $configuration = $this->childConfiguration();
        $database = self::section($configuration, 'database');
        $configuration['database'] = [...$database, 'connections' => [...self::section($database, 'connections'), 'inplace_admin' => config('database.connections.inplace_admin')]];

        $this->assertRefusedWithoutWrites($configuration, []);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    /**
     * @param  array<array-key, mixed>  $configuration
     * @return array<array-key, mixed>
     */
    private static function section(array $configuration, string $key): array
    {
        $section = $configuration[$key] ?? [];

        return is_array($section) ? $section : [];
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @param  array<string, string>  $ambient
     */
    private function assertRefusedWithoutWrites(array $configuration, array $ambient): void
    {
        $before = $this->checksums();
        $directory = storage_path('framework/dedicated-imports/refusal-' . bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory, 0700);
        $path = $directory . '/config.php';
        File::put($path, '<?php return ' . var_export($configuration, true) . ';');
        try {
            $environment = [...array_fill_keys(array_keys([...getenv(), ...$_ENV]), false), ...$ambient, 'APP_CONFIG_CACHE' => $path];
            $process = new Process([PHP_BINARY, self::text(config('migration-assistant.dedicated_process.entry')), 'voyager-importer:import', '--in-place', '--in-place-process', '--only=pages,translations', '--site-id=' . $this->siteId, '--locale-map=fr_FR=fr', '--source-label=voyager-same-database', '--json'], base_path(), $environment, null, null);
            $process->run();
        } finally {
            File::deleteDirectory($directory);
        }

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('profile_database_mismatch', data_get(json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR), 'reason'), $process->getOutput());
        $this->assertSame($before, $this->checksums());
    }

    /** @return array<string, mixed> */
    private function childConfiguration(): array
    {
        /** @var array<string, mixed> $current */
        $current = config()->all();

        return resolve(BuildDedicatedImportConfigurationAction::class)->handle($current, 'inplace_inspector', 'inplace_reader', 'inplace_writer');
    }

    /**
     * @param  array<string, bool|string>  $parameters
     * @return array{int, array<string, mixed>}
     */
    private function launch(string $command, array $parameters): array
    {
        $exit = Artisan::call($command, $parameters);
        $output = trim(Artisan::output());
        $start = strpos($output, '{');
        $decoded = $start === false ? null : json_decode(substr($output, $start), true);

        return [$exit, is_array($decoded) ? $decoded : ['raw' => $output]];
    }

    /** @return array<string, string> */
    private function checksums(): array
    {
        $checksums = [];
        foreach ($this->admin->select('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME', [$this->environment->database, 'BASE TABLE']) as $row) {
            $name = self::text(data_get($row, 'name'));
            $checksums[$name] = self::text(data_get($this->admin->selectOne(sprintf('CHECKSUM TABLE `%s` EXTENDED', str_replace('`', '``', $name))), 'Checksum'));
        }

        return $checksums;
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(array $tables): array
    {
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = array_values(array_map(static fn (object $row): array => get_object_vars($row), $this->admin->table($table)->orderBy('id')->get()->all()));
        }

        return $rows;
    }
}
