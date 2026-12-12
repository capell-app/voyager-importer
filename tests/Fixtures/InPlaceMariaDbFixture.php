<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Capell\MigrationAssistant\Actions\BuildDedicatedImportConfigurationAction;
use Capell\MigrationAssistant\Actions\ExecuteImportRollbackAction;
use Capell\MigrationAssistant\Actions\InstallMigrationAssistantPermissionsAction;
use Capell\MigrationAssistant\Data\RollbackExecutionResultData;
use Capell\MigrationAssistant\Enums\MigrationAssistantPermission;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Support\InPlaceMariaDbSeries;
use Capell\MigrationAssistant\Support\SafeFailureCause;
use Capell\Tests\Fixtures\Models\User;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use WeakMap;

final class InPlaceMariaDbFixture
{
    private static string $lastOutput = '';

    /** @var list<array{file: string, line: int}> */
    private static array $lastDefaultTrace = [];

    private static bool $recordDefaultTrace = false;

    /** @var WeakMap<Connection, bool>|null */
    private static ?WeakMap $tracedConnections = null;

    public static function environment(): InPlaceMariaDbEnvironment
    {
        return InPlaceMariaDbEnvironment::fromEnvironment() ?? throw new RuntimeException(InPlaceMariaDbEnvironment::skipReason());
    }

    /** @return array{source: Connection, writer: Connection, admin: Connection, actor: User} */
    public static function create(): array
    {
        $environment = self::environment();
        $admin = DB::connection();
        expect($admin->getDriverName())->toBeIn(['mysql', 'mariadb'])
            ->and($admin->getDatabaseName())->toBe($environment->database);
        $server = $admin->selectOne('SELECT VERSION() AS version');
        expect(InPlaceMariaDbSeries::fromVersion(data_get($server, 'version')))->not->toBeNull();
        $admin->table('settings')->insert(['id' => 1, 'key' => 'fixture.site_name', 'value' => 'Synthetic same-database fixture', 'type' => 'text', 'group' => 'fixture']);
        // Installation belongs to the parent fixture; the ordinary child receives permission SELECT only.
        InstallMigrationAssistantPermissionsAction::run();
        $actor = User::factory()->create();
        $actor->assignRole(Role::findOrCreate('super_admin'));
        $actor->givePermissionTo(Permission::findOrCreate(MigrationAssistantPermission::ImportSessionRollback->value));
        self::grantTablePrivileges($admin, $environment);
        $base = $admin->getConfig();
        if (! is_array($base)) {
            throw new RuntimeException('The owned database connection configuration is unavailable.');
        }

        // A resolved Connection config includes its internal name; each new profile must receive its own key.
        unset($base['name']);
        config([
            'database.connections.inplace_admin' => $base,
            'database.connections.inplace_reader' => [...$base, 'username' => $environment->readerUsername, 'password' => $environment->readerPassword],
            'database.connections.inplace_writer' => [...$base, 'username' => $environment->writerUsername, 'password' => $environment->writerPassword],
        ]);
        DB::purge('inplace_reader');
        DB::purge('inplace_writer');
        $source = DB::connection('inplace_reader');
        $writer = DB::connection('inplace_writer');
        expect($source->getName())->toBe('inplace_reader')->and($writer->getName())->toBe('inplace_writer');
        expect($source->getPdo())->not->toBe($writer->getPdo());
        $readerAccount = $source->selectOne('SELECT CURRENT_USER() AS account');
        $writerAccount = $writer->selectOne('SELECT CURRENT_USER() AS account');
        expect(data_get($readerAccount, 'account'))->toBe($environment->account($environment->readerUsername))
            ->and(data_get($writerAccount, 'account'))->toBe($environment->account($environment->writerUsername));
        config(['voyager-importer.in_place.reader_connection' => 'inplace_reader', 'voyager-importer.in_place.writer_connection' => 'inplace_writer']);

        return ['source' => $source, 'writer' => $writer, 'admin' => $admin, 'actor' => $actor];
    }

    /** @return array{write_plan_digest: string, write_plan: array<string, mixed>} */
    public static function preview(int $actorId): array
    {
        $environment = self::environment();
        expect(self::invoke('voyager-importer:import', [
            '--source-label' => 'inplace-fixture', '--only' => 'settings',
            '--in-place' => true, '--actor-id' => (string) $actorId, '--json' => true,
        ]))->toBe(0);
        $output = self::output();
        expect($output)->not->toContain($environment->readerUsername)->not->toContain($environment->writerUsername);
        $preview = self::decode($output);
        expect($preview)->toHaveKeys(['write_plan_digest', 'write_plan']);
        expect($preview['write_plan_digest'])->toBeString()->toMatch('/\A[a-f0-9]{64}\z/D');

        $digest = $preview['write_plan_digest'] ?? null;
        $plan = $preview['write_plan'] ?? null;
        if (! is_string($digest) || ! is_array($plan)) {
            throw new RuntimeException('The preview requires a typed digest and physical plan.');
        }

        return ['write_plan_digest' => $digest, 'write_plan' => self::objectKeys($plan)];
    }

    /** @return array<string, mixed> */
    public static function executeOptions(int $actorId, string $digest): array
    {
        return [
            '--source-label' => 'inplace-fixture', '--only' => 'settings',
            '--in-place' => true, '--write-plan-digest' => $digest, '--actor-id' => (string) $actorId,
            '--execute' => true, '--force' => true, '--no-interaction' => true, '--json' => true,
        ];
    }

    /** @param array<string, mixed> $options */
    public static function invoke(string $command, array $options, int $expectedExit = 0): int
    {
        $exit = self::protectedDefault(fn (): int => Artisan::call($command, $options));
        self::$lastOutput = Artisan::output();
        $decoded = json_decode(self::$lastOutput, true);
        $diagnostic = ['output_bytes' => strlen(self::$lastOutput), 'json_error' => json_last_error_msg(), 'default_trace' => self::$lastDefaultTrace];
        if (is_array($decoded)) {
            $reason = $decoded['reason'] ?? null;
            if (is_string($reason) && preg_match('/\A[a-z_]{1,80}\z/D', $reason) === 1) {
                $diagnostic['reason'] = $reason;
            }

            // Production emits this through SafeFailureCause; it contains fixed refusal text or SQLSTATE/errno only.
            $cause = $decoded['cause'] ?? null;
            if (is_string($cause) && strlen($cause) <= 350) {
                $diagnostic['safe_cause'] = $cause;
            }
        }

        Assert::assertSame($expectedExit, $exit, json_encode($diagnostic, JSON_THROW_ON_ERROR));

        return $exit;
    }

    public static function output(): string
    {
        return self::$lastOutput;
    }

    /** @param array<string, mixed> $options */
    public static function refuse(array $options, string $reason): int
    {
        $exit = self::invoke('voyager-importer:import', $options, expectedExit: 1);
        expect($exit)->toBe(1);
        $result = self::decode(self::output());
        expect($result)->toHaveKeys(['refused', 'reason']);
        expect($result['refused'])->toBeTrue()->and($result['reason'])->toBe($reason);

        return $exit;
    }

    public static function rollback(ImportRollbackReport $report, User $actor): RollbackExecutionResultData
    {
        try {
            return self::protectedDefault(fn (): RollbackExecutionResultData => ExecuteImportRollbackAction::run($report, actor: $actor));
        } catch (QueryException $queryException) {
            throw new RuntimeException(json_encode(['safe_cause' => SafeFailureCause::describe($queryException), 'default_trace' => self::$lastDefaultTrace], JSON_THROW_ON_ERROR), $queryException->getCode(), $queryException);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function protectedDefault(Closure $callback): mixed
    {
        $default = DB::getDefaultConnection();
        $connection = DB::connection($default);
        $pdo = $connection->getPdo();
        $transactionLevel = $connection->transactionLevel();
        expect($transactionLevel)->toBe(0)->and($pdo->inTransaction())->toBeFalse();
        $readOnly = self::readOnly($pdo);
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        self::registerDefaultTrace($connection);
        self::$lastDefaultTrace = [];
        $wasRecording = self::$recordDefaultTrace;
        self::$recordDefaultTrace = true;
        try {
            expect(self::readOnly($pdo))->toBe(1);

            return $callback();
        } finally {
            self::$recordDefaultTrace = $wasRecording;
            try {
                expect(DB::getDefaultConnection())->toBe($default)
                    ->and(DB::connection($default)->getPdo())->toBe($pdo)
                    ->and(DB::connection($default)->transactionLevel())->toBe($transactionLevel)
                    ->and($pdo->inTransaction())->toBeFalse()
                    ->and(self::readOnly($pdo))->toBe(1);
            } finally {
                $pdo->exec($readOnly === 1 ? 'SET SESSION TRANSACTION READ ONLY' : 'SET SESSION TRANSACTION READ WRITE');
            }
        }
    }

    /**
     * Runs the callback as a dedicated import process would be bootstrapped: the restricted writer is the default, the
     * inspector, reader and writer are the only database profiles, stores are synchronous and no administrative
     * credential is in the environment. The parent harness configuration is restored afterwards.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function dedicatedProcess(Closure $callback): mixed
    {
        $environment = self::environment();
        $connections = config('database.connections');
        $default = DB::getDefaultConnection();
        $stores = ['queue.default' => config('queue.default'), 'cache.default' => config('cache.default'), 'session.driver' => config('session.driver')];
        $variables = [];
        foreach (['DB_USERNAME', 'DB_PASSWORD'] as $name) {
            $variables[$name] = getenv($name);
            putenv($name);
        }

        if (! is_array($connections) || ! is_array($connections['inplace_admin'] ?? null)) {
            throw new RuntimeException('Create the fixture before entering the dedicated process.');
        }

        $inspector = [...$connections['inplace_admin'], 'username' => $environment->inspectorUsername, 'password' => $environment->inspectorPassword];
        foreach (array_keys(DB::getConnections()) as $name) {
            DB::purge($name);
        }

        config([
            'database.connections' => ['inplace_inspector' => $inspector, 'inplace_reader' => $connections['inplace_reader'], 'inplace_writer' => $connections['inplace_writer']],
            'database.default' => 'inplace_writer',
            'queue.default' => 'sync', 'cache.default' => 'array', 'session.driver' => 'array',
            'voyager-importer.in_place.inspector_connection' => 'inplace_inspector',
            BuildDedicatedImportConfigurationAction::MARKER => true,
        ]);
        // Stands in for the launcher's configuration cache so the import actions can be exercised in this process;
        // InPlaceMariaDbChildProcessTest proves the real child bootstrap end to end.
        app()->instance('config_loaded_from_cache', true);
        DB::setDefaultConnection('inplace_writer');
        try {
            return $callback();
        } finally {
            foreach (array_keys(DB::getConnections()) as $name) {
                DB::purge($name);
            }

            config(['database.connections' => $connections, 'database.default' => $default, 'voyager-importer.in_place.inspector_connection' => null, BuildDedicatedImportConfigurationAction::MARKER => null, ...$stores]);
            app()->instance('config_loaded_from_cache', false);
            DB::setDefaultConnection($default);
            foreach ($variables as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    public static function key(Model $model): int
    {
        $key = $model->getKey();
        if ((! is_int($key) && ! is_string($key)) || ! ctype_digit((string) $key) || (int) $key < 1) {
            throw new RuntimeException('The fixture requires a positive numeric model identity.');
        }

        return (int) $key;
    }

    public static function scalar(PDO $pdo, string $query): int|string
    {
        $statement = $pdo->query($query);
        if ($statement === false) {
            throw new RuntimeException('The fixture scalar query could not be prepared.');
        }

        $value = $statement->fetchColumn();
        if (! is_int($value) && ! is_string($value)) {
            throw new RuntimeException('The fixture scalar query requires a scalar result.');
        }

        return $value;
    }

    /** @return array<string, mixed> */
    public static function decode(string $output): array
    {
        $value = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new RuntimeException('Expected an importer JSON object.');
        }

        return self::objectKeys($value);
    }

    /**
     * The importer refuses schema-level grants, so the least-privilege accounts get table-level grants only, applied to the
     * tables the migrations just created: SELECT on every table for the reader, and SELECT plus row writes on the planned
     * destination tables for the writer. The provisioning script creates the accounts with no privileges at all.
     */
    private static function grantTablePrivileges(Connection $admin, InPlaceMariaDbEnvironment $environment): void
    {
        $database = $environment->database;
        $tables = [];
        foreach ($admin->select('SELECT TABLE_NAME AS table_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?', [$database, 'BASE TABLE']) as $row) {
            $name = data_get($row, 'table_name');
            if (is_string($name)) {
                $tables[] = $name;
            }
        }

        $writeTables = ['capell_settings', 'capell_import_sessions', 'capell_import_source_keys', 'capell_database_source_labels', 'capell_import_rollback_reports', 'capell_import_rollback_audits'];
        $accounts = ['reader' => "'" . $environment->readerUsername . "'@'%'", 'writer' => "'" . $environment->writerUsername . "'@'%'"];
        foreach ($accounts as $account) {
            $admin->statement('REVOKE ALL PRIVILEGES, GRANT OPTION FROM ' . $account);
        }

        foreach ($tables as $table) {
            foreach ($accounts as $account) {
                $admin->statement(sprintf('GRANT SELECT ON `%s`.`%s` TO %s', $database, $table, $account));
            }

            if (in_array($table, $writeTables, true)) {
                $admin->statement(sprintf('GRANT INSERT, UPDATE, DELETE ON `%s`.`%s` TO %s', $database, $table, $accounts['writer']));
            }
        }

        // The dedicated-process metadata inspector reads the server catalogue only: global SELECT, nothing else.
        $inspector = "'" . $environment->inspectorUsername . "'@'%'";
        $admin->statement('REVOKE ALL PRIVILEGES, GRANT OPTION FROM ' . $inspector);
        $admin->statement('GRANT SELECT ON *.* TO ' . $inspector);
        // The reader proves routine, proxy, role and function absence from the server catalogue.
        foreach (['procs_priv', 'proxies_priv', 'roles_mapping', 'func'] as $catalogue) {
            $admin->statement(sprintf('GRANT SELECT ON `mysql`.`%s` TO %s', $catalogue, $accounts['reader']));
        }
    }

    private static function readOnly(PDO $pdo): int
    {
        $value = self::scalar($pdo, 'SELECT @@SESSION.tx_read_only');
        if (! in_array($value, [0, 1, '0', '1'], true)) {
            throw new RuntimeException('The fixture read-only session state is unavailable.');
        }

        return (int) $value;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<string, mixed>
     */
    private static function objectKeys(array $value): array
    {
        $object = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new RuntimeException('Expected named importer JSON object keys.');
            }

            $object[$key] = $item;
        }

        return $object;
    }

    private static function registerDefaultTrace(Connection $connection): void
    {
        self::$tracedConnections ??= new WeakMap;
        if (isset(self::$tracedConnections[$connection])) {
            return;
        }

        self::$tracedConnections[$connection] = true;
        $root = dirname(__DIR__, 4);
        $roots = [$root . '/packages/' => 'packages/', $root . '/tests/' => 'tests/'];
        $core = realpath($root . '/vendor/capell-app/core');
        if (is_string($core)) {
            $roots[$core . '/'] = 'vendor/capell-app/core/';
        }

        // Deliberately accept no query/bindings parameters. Only projected first-party file:line frames survive.
        $connection->beforeExecuting(static function () use ($roots): void {
            if (! self::$recordDefaultTrace) {
                return;
            }

            $trace = [];
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60) as $frame) {
                $file = $frame['file'] ?? null;
                $line = $frame['line'] ?? null;
                if (! is_string($file) || ! is_int($line) || $file === __FILE__) {
                    continue;
                }

                foreach ($roots as $prefix => $relative) {
                    if (str_starts_with($file, $prefix)) {
                        $trace[] = ['file' => $relative . substr($file, strlen($prefix)), 'line' => $line];
                        break;
                    }
                }

                if (count($trace) >= 8) {
                    break;
                }
            }

            self::$lastDefaultTrace = $trace;
        });
    }
}
