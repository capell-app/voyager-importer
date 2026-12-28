<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\MariaDB;

use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportRollbackReport;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\DatabaseImportWriteGuard;
use Capell\MigrationAssistant\Support\DatabaseServerIdentity;
use Capell\MigrationAssistant\Support\DatabaseSessionLockChallenge;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\Tests\Fixtures\Models\User;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbFixture;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbTestCase;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceUnsafeCastSettingsProperty;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceUnsafeSettingsCast;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

final class InPlaceMariaDbExecutionTest extends InPlaceMariaDbTestCase
{
    public function test_uses_real_read_only_and_restricted_writer_accounts_rather_than_relying_on_connection_labels(): void
    {
        ['source' => $source, 'writer' => $writer, 'admin' => $admin] = InPlaceMariaDbFixture::create();
        $before = $source->table('settings')->orderBy('id')->get()->toJson();
        InPlaceMariaDbFixture::protectedDefault(static function () use ($admin): void {
            expect(fn () => $admin->table('settings')->where('id', 1)->update(['value' => 'Forbidden default write']))->toThrow(QueryException::class);
        });

        expect(fn () => $source->table('settings')->where('id', 1)->update(['value' => 'Forbidden reader write']))->toThrow(QueryException::class)
            ->and(fn () => $writer->table('settings')->where('id', 1)->update(['value' => 'Forbidden writer write']))->toThrow(QueryException::class)
            ->and(fn () => $writer->statement('CREATE TABLE forbidden_ddl (id INT)'))->toThrow(QueryException::class)
            ->and($source->table('settings')->orderBy('id')->get()->toJson())->toBe($before);
    }

    public function test_previews_without_writes_then_imports_reruns_and_uses_its_setting_again_after_an_undo(): void
    {
        ['source' => $source, 'writer' => $writer, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $before = $source->table('settings')->orderBy('id')->get()->toJson();
        $sessionCount = ImportSession::query()->count();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        expect(ImportSession::query()->count())->toBe($sessionCount)
            ->and($writer->table('capell_settings')->count())->toBe(0);
        $options = InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']);
        expect(InPlaceMariaDbFixture::invoke('voyager-importer:import', $options))->toBe(0);
        $first = InPlaceMariaDbFixture::decode(InPlaceMariaDbFixture::output());
        expect(data_get($first, 'entities.settings.created'))->toBe(1)
            ->and($writer->table('capell_settings')->where('group', 'fixture')->where('name', 'site_name')->value('payload'))->toBe(json_encode('Synthetic same-database fixture', JSON_THROW_ON_ERROR));
        $session = ImportSession::query()->where('uuid', $first['session'])->firstOrFail();
        $manifest = DatabaseSourceManifest::fromArray($session->manifest ?? []);
        $manifest->assertUnchanged();
        $report = ImportRollbackReport::query()->where('import_session_id', $session->getKey())->sole();
        // Both the omitted logical source and an explicit default source must use the restricted profiles.
        $options['--connection'] = DB::getDefaultConnection();
        expect(InPlaceMariaDbFixture::invoke('voyager-importer:import', $options))->toBe(0);
        $second = InPlaceMariaDbFixture::decode(InPlaceMariaDbFixture::output());
        expect(data_get($second, 'entities.settings.skipped'))->toBe(1)
            ->and($writer->table('capell_settings')->count())->toBe(1)
            ->and($source->table('settings')->orderBy('id')->get()->toJson())->toBe($before);
        $rollback = InPlaceMariaDbFixture::rollback($report, $actor);
        // A setting has no bin, so it stays with its source key, and the same import finds it again.
        expect([$rollback->deleted, $rollback->stays])->toBe([0, ['setting' => 1]])
            ->and($rollback->skipped)->toBe([])
            ->and($writer->table('capell_settings')->count())->toBe(1)
            ->and($source->table('settings')->orderBy('id')->get()->toJson())->toBe($before)
            ->and($writer->table(TableName::resolve('import_source_keys'))->where('source_identity', $manifest->sourceIdentity)->count())->toBe(1)
            ->and(InPlaceMariaDbFixture::invoke('voyager-importer:import', $options))->toBe(0)
            ->and(data_get(InPlaceMariaDbFixture::decode(InPlaceMariaDbFixture::output()), 'entities.settings.skipped'))->toBe(1)
            ->and($writer->table('capell_settings')->count())->toBe(1);
    }

    public function test_refuses_physical_storage_alias_drift_after_preview_before_any_execution_writes(): void
    {
        ['source' => $source, 'writer' => $writer, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        $before = $source->table('settings')->get()->toJson();
        $sessionCount = ImportSession::query()->count();
        config(['capell.database.table_aliases.import_source_keys' => 'settings']);

        expect(InPlaceMariaDbFixture::refuse(InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']), 'physical_overlap'))->toBe(1)
            ->and($writer->table('capell_import_sessions')->count())->toBe($sessionCount)
            ->and($writer->table('capell_settings')->count())->toBe(0)
            ->and($source->table('settings')->get()->toJson())->toBe($before);
    }

    public function test_refuses_a_source_table_privilege_added_to_the_writer_after_preview_before_execution_writes(): void
    {
        ['source' => $source, 'writer' => $writer, 'admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        $before = $source->table('settings')->get()->toJson();
        $sessionCount = ImportSession::query()->count();
        $admin->statement('GRANT UPDATE ON `' . InPlaceMariaDbFixture::environment()->database . '`.`settings` TO ' . InPlaceMariaDbFixture::environment()->writerAccountLiteral());
        try {
            expect(InPlaceMariaDbFixture::refuse(InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']), 'privilege_outside_plan'))->toBe(1)
                ->and($writer->table('capell_import_sessions')->count())->toBe($sessionCount)
                ->and($writer->table('capell_settings')->count())->toBe(0)
                ->and($source->table('settings')->get()->toJson())->toBe($before);
        } finally {
            $admin->statement('REVOKE UPDATE ON `' . InPlaceMariaDbFixture::environment()->database . '`.`settings` FROM ' . InPlaceMariaDbFixture::environment()->writerAccountLiteral());
        }
    }

    public function test_refuses_a_destination_trigger_without_invoking_it_or_requiring_trigger_on_the_restricted_writer(): void
    {
        ['source' => $source, 'writer' => $writer, 'admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        $before = $source->table('settings')->get()->toJson();
        $sessionCount = ImportSession::query()->count();
        $admin->unprepared('CREATE TRIGGER inplace_forbidden_side_effect AFTER INSERT ON capell_settings FOR EACH ROW UPDATE settings SET value = NEW.payload WHERE id = 1');
        try {
            expect(InPlaceMariaDbFixture::refuse(InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']), 'destination_trigger'))->toBe(1)
                ->and($writer->table('capell_import_sessions')->count())->toBe($sessionCount)
                ->and($writer->table('capell_settings')->count())->toBe(0)
                ->and($source->table('settings')->get()->toJson())->toBe($before);
        } finally {
            $admin->unprepared('DROP TRIGGER inplace_forbidden_side_effect');
        }
    }

    public function test_allows_destination_child_references_to_protected_host_users_without_granting_user_writes(): void
    {
        ['source' => $source, 'writer' => $writer, 'admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $edges = $admin->select('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME = ?', ['capell_import_sessions', 'users']);
        expect($edges)->not->toBeEmpty();
        $beforeUsers = $source->table('users')->orderBy('id')->get()->toJson();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));

        expect(InPlaceMariaDbFixture::invoke('voyager-importer:import', InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest'])))->toBe(0)
            ->and($writer->table('capell_settings')->count())->toBe(1)
            ->and($source->table('users')->orderBy('id')->get()->toJson())->toBe($beforeUsers);
    }

    public function test_refuses_destination_parent_cascades_into_a_protected_child_before_execution_writes(): void
    {
        ['source' => $source, 'writer' => $writer, 'admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        $before = $source->table('settings')->get()->toJson();
        $admin->statement('ALTER TABLE settings ADD COLUMN imported_setting_id BIGINT UNSIGNED NULL, ADD CONSTRAINT inplace_reverse_cascade FOREIGN KEY (imported_setting_id) REFERENCES capell_settings(id) ON DELETE CASCADE');
        try {
            expect(InPlaceMariaDbFixture::refuse(InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']), 'protected_cascade'))->toBe(1)
                ->and($writer->table('capell_import_sessions')->count())->toBe(0)
                ->and($writer->table('capell_settings')->count())->toBe(0);
            $after = $source->table('settings')->get(['id', 'key', 'value', 'type', 'group'])->toJson();
            expect($after)->toBe($before);
        } finally {
            $admin->statement('ALTER TABLE settings DROP FOREIGN KEY inplace_reverse_cascade, DROP COLUMN imported_setting_id');
        }
    }

    public function test_refuses_a_cascade_from_another_schema_into_a_destination_table_before_execution_writes(): void
    {
        // Only the inspector's global SELECT can see a child table in another schema; if a MariaDB series hid it, the cascade would be missed.
        ['writer' => $writer, 'admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        $other = '`' . InPlaceMariaDbFixture::environment()->otherDatabase . '`';
        $admin->statement('CREATE TABLE ' . $other . '.inplace_foreign_child (id INT PRIMARY KEY, setting_id BIGINT UNSIGNED NULL, CONSTRAINT inplace_foreign_cascade FOREIGN KEY (setting_id) REFERENCES `' . $admin->getDatabaseName() . '`.capell_settings(id) ON DELETE CASCADE) ENGINE=InnoDB');
        try {
            expect(InPlaceMariaDbFixture::refuse(InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']), 'protected_cascade'))->toBe(1)
                ->and($writer->table('capell_import_sessions')->count())->toBe(0)
                ->and($writer->table('capell_settings')->count())->toBe(0);
        } finally {
            $admin->statement('DROP TABLE ' . $other . '.inplace_foreign_child');
        }
    }

    public function test_refuses_rollback_target_configuration_drift_without_deleting_either_physical_setting_table(): void
    {
        ['source' => $source, 'writer' => $writer, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        expect(InPlaceMariaDbFixture::invoke('voyager-importer:import', InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest'])))->toBe(0);
        $first = InPlaceMariaDbFixture::decode(InPlaceMariaDbFixture::output());
        $session = ImportSession::query()->where('uuid', $first['session'])->firstOrFail();
        $report = ImportRollbackReport::query()->where('import_session_id', $session->getKey())->sole();
        $beforeSource = $source->table('settings')->get()->toJson();
        $beforeTarget = $writer->table('capell_settings')->get()->toJson();
        config(['settings.repositories.database.table' => 'settings']);
        try {
            InPlaceMariaDbFixture::rollback($report, $actor);
            self::fail('Expected rollback plan drift refusal.');
        } catch (ImportRefusedException $exception) {
            self::assertSame(InPlaceDatabaseRefusalReason::PlanChanged->value, $exception->getCode());
        }

        expect($source->table('settings')->get()->toJson())->toBe($beforeSource)
            ->and($writer->table('capell_settings')->get()->toJson())->toBe($beforeTarget)
            ->and($writer->table('capell_import_rollback_audits')->count())->toBe(0);
    }

    public function test_refuses_an_actual_protected_model_before_invoking_an_import_callback_even_though_the_database_would_also_deny_it(): void
    {
        ['source' => $source, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        expect(InPlaceMariaDbFixture::invoke('voyager-importer:import', InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest'])))->toBe(0);
        $first = InPlaceMariaDbFixture::decode(InPlaceMariaDbFixture::output());
        $session = ImportSession::query()->where('uuid', $first['session'])->firstOrFail();
        $manifest = DatabaseSourceManifest::fromArray($session->manifest ?? []);
        $called = false;
        $beforeUsers = $source->table('users')->orderBy('id')->get()->toJson();
        $apply = static function (User $user, array $values) use (&$called): User {
            $called = true;
            $user->forceFill(['name' => $values['name'], 'email' => 'forbidden@example.test', 'password' => 'synthetic'])->saveQuietly();

            return $user;
        };

        expect(fn () => resolve(SourceKeyImporter::class)->import($session, 'user', $manifest->sourceKey('forbidden'), ['name' => 'Forbidden target'], User::class, $apply))
            ->toThrow(ImportRefusedException::class)
            ->and($called)->toBeFalse()
            ->and($source->table('users')->orderBy('id')->get()->toJson())->toBe($beforeUsers);
    }

    public function test_refuses_effective_public_write_grants_before_a_session_is_recorded(): void
    {
        ['source' => $source, 'writer' => $writer, 'admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        $before = $source->table('settings')->get()->toJson();
        $admin->statement('GRANT UPDATE ON `' . InPlaceMariaDbFixture::environment()->database . '`.`settings` TO PUBLIC');
        try {
            expect(InPlaceMariaDbFixture::refuse(InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']), 'privilege_outside_plan'))->toBe(1)
                ->and($writer->table('capell_import_sessions')->count())->toBe(0)
                ->and($source->table('settings')->get()->toJson())->toBe($before);
        } finally {
            $admin->statement('REVOKE UPDATE ON `' . InPlaceMariaDbFixture::environment()->database . '`.`settings` FROM PUBLIC');
        }
    }

    public function test_refuses_routine_level_execute_grants_that_global_and_table_privilege_views_do_not_describe(): void
    {
        ['source' => $source, 'writer' => $writer, 'admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        $before = $source->table('settings')->get()->toJson();
        $admin->unprepared("CREATE PROCEDURE inplace_source_mutator() SQL SECURITY DEFINER UPDATE settings SET value = 'Forbidden routine write' WHERE id = 1");
        $admin->statement('GRANT EXECUTE ON PROCEDURE `' . InPlaceMariaDbFixture::environment()->database . '`.`inplace_source_mutator` TO ' . InPlaceMariaDbFixture::environment()->writerAccountLiteral());
        try {
            expect(InPlaceMariaDbFixture::refuse(InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']), 'privilege_outside_plan'))->toBe(1)
                ->and($writer->table('capell_import_sessions')->count())->toBe(0)
                ->and($source->table('settings')->get()->toJson())->toBe($before);
        } finally {
            $admin->statement('REVOKE EXECUTE ON PROCEDURE `' . InPlaceMariaDbFixture::environment()->database . '`.`inplace_source_mutator` FROM ' . InPlaceMariaDbFixture::environment()->writerAccountLiteral());
            $admin->unprepared('DROP PROCEDURE inplace_source_mutator');
        }
    }

    public function test_refuses_a_writer_profile_repointed_to_another_owned_schema_before_writes(): void
    {
        ['source' => $source, 'admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        $before = $source->table('settings')->get()->toJson();
        $database = config('database.connections.inplace_writer.database');
        $admin->statement('GRANT SELECT ON `' . InPlaceMariaDbFixture::environment()->otherDatabase . '`.`profile_probe` TO ' . InPlaceMariaDbFixture::environment()->writerAccountLiteral());
        config(['database.connections.inplace_writer.database' => InPlaceMariaDbFixture::environment()->otherDatabase]);
        DB::purge('inplace_writer');
        try {
            expect(InPlaceMariaDbFixture::refuse(InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']), 'profile_database_mismatch'))->toBe(1)
                ->and($source->table('capell_import_sessions')->count())->toBe(0)
                ->and($source->table('capell_settings')->count())->toBe(0)
                ->and($source->table('settings')->get()->toJson())->toBe($before);
        } finally {
            config(['database.connections.inplace_writer.database' => $database]);
            DB::purge('inplace_writer');
            $admin->statement('REVOKE SELECT ON `' . InPlaceMariaDbFixture::environment()->otherDatabase . '`.`profile_probe` FROM ' . InPlaceMariaDbFixture::environment()->writerAccountLiteral());
        }
    }

    public function test_refuses_a_metadata_profile_without_complete_schema_visibility_before_writes(): void
    {
        ['source' => $source, 'writer' => $writer, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        $before = $source->table('settings')->get()->toJson();
        config(['database.connections.inplace_limited_metadata' => config('database.connections.inplace_reader')]);
        $options = InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']);
        $options['--connection'] = 'inplace_limited_metadata';
        try {
            expect(InPlaceMariaDbFixture::refuse($options, 'metadata_visibility'))->toBe(1)
                ->and($writer->table('capell_import_sessions')->count())->toBe(0)
                ->and($writer->table('capell_settings')->count())->toBe(0)
                ->and($source->table('settings')->get()->toJson())->toBe($before);
        } finally {
            DB::purge('inplace_limited_metadata');
            config(['database.connections.inplace_limited_metadata' => null]);
        }
    }

    public function test_rejects_property_only_custom_casts_before_preview_or_cast_callbacks(): void
    {
        ['source' => $source, 'writer' => $writer] = InPlaceMariaDbFixture::create();
        $before = $source->table('settings')->get()->toJson();
        InPlaceUnsafeSettingsCast::$invoked = false;
        config(['settings.repositories.database.model' => InPlaceUnsafeCastSettingsProperty::class]);
        $options = ['--in-place' => true, '--only' => 'settings', '--source-label' => 'unsafe-cast', '--json' => true];
        expect(InPlaceMariaDbFixture::refuse($options, 'unsupported_capability'))->toBe(1)
            ->and(InPlaceUnsafeSettingsCast::$invoked)->toBeFalse()
            ->and($writer->table('capell_import_sessions')->count())->toBe(0)
            ->and($writer->table('capell_settings')->count())->toBe(0)
            ->and($source->table('settings')->get()->toJson())->toBe($before);
    }

    public function test_preserves_both_profile_handles_before_refusing_any_laravel_or_raw_pdo_transaction(): void
    {
        ['source' => $reader, 'writer' => $writer] = InPlaceMariaDbFixture::create();
        foreach ([[$reader, true], [$writer, true], [$reader, false], [$writer, false]] as [$active, $laravel]) {
            $readerPdo = $reader->getPdo();
            $writerPdo = $writer->getPdo();
            if ($laravel) {
                $active->beginTransaction();
            } else {
                $active->getPdo()->beginTransaction();
            }
            try {
                try {
                    DatabaseImportWriteGuard::fresh('inplace_reader', 'inplace_writer');
                    self::fail('Expected existing transaction refusal.');
                } catch (ImportRefusedException $exception) {
                    self::assertSame(InPlaceDatabaseRefusalReason::Unsupported->value, $exception->getCode());
                }
                expect($reader->getPdo())->toBe($readerPdo)->and($writer->getPdo())->toBe($writerPdo)
                    ->and($active->getPdo()->inTransaction())->toBeTrue()
                    ->and($active->transactionLevel())->toBe($laravel ? 1 : 0);
            } finally {
                if ($laravel) {
                    $active->rollBack();
                } else {
                    $active->getPdo()->rollBack();
                }
            }
        }
    }

    public function test_quotes_already_physical_qualified_tables_without_reapplying_a_connection_prefix(): void
    {
        ['source' => $reader] = InPlaceMariaDbFixture::create();
        $prefix = $reader->getTablePrefix();
        $reader->setTablePrefix('driver_');
        try {
            expect(DatabaseImportWriteGuard::qualifiedTable($reader, 'capell_settings'))
                ->toBe('`' . InPlaceMariaDbFixture::environment()->database . '`.`capell_settings`');
        } finally {
            $reader->setTablePrefix($prefix);
        }
    }

    public function test_refuses_a_mismatched_endpoint_before_opening_or_writing_through_that_profile(): void
    {
        ['source' => $source, 'admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        $before = $source->table('settings')->get()->toJson();
        $host = config('database.connections.inplace_writer.host');
        config(['database.connections.inplace_writer.host' => 'mismatched-endpoint.invalid']);
        DB::purge('inplace_writer');
        try {
            expect(InPlaceMariaDbFixture::refuse(InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']), 'profile_database_mismatch'))->toBe(1)
                ->and($admin->table('capell_import_sessions')->count())->toBe(0)
                ->and($source->table('settings')->get()->toJson())->toBe($before);
        } finally {
            config(['database.connections.inplace_writer.host' => $host]);
            DB::purge('inplace_writer');
        }
    }

    public function test_refuses_colliding_static_server_fingerprints_without_shared_session_lock_ownership_and_releases_its_lock(): void
    {
        $staticIdentity = static fn (string $sql): object => str_contains($sql, 'VERSION()')
            ? (object) ['version' => '10.11.19-MariaDB']
            : (object) ['server_id' => 1, 'server_port' => 3306, 'database_name' => 'same_schema'];
        expect(DatabaseServerIdentity::mysqlIdentity($staticIdentity))
            ->toBe(DatabaseServerIdentity::mysqlIdentity($staticIdentity));
        $released = false;
        $logical = static function (string $sql, array $bindings) use (&$released): mixed {
            return match ($sql) {
                'SELECT CONNECTION_ID()' => 41,
                'SELECT GET_LOCK(?, 0)' => 1,
                'SELECT RELEASE_LOCK(?)' => (function () use (&$released): int {
                    $released = true;

                    return 1;
                })(),
                'SELECT IS_USED_LOCK(?)' => null,
                default => throw new LogicException('Unexpected challenge operation.'),
            };
        };
        try {
            (new DatabaseSessionLockChallenge)->handle($logical, static fn (string $sql, array $bindings): mixed => null, static fn (string $sql, array $bindings): int => 41);
            self::fail('Expected a physical-server refusal despite colliding static identity.');
        } catch (ImportRefusedException $exception) {
            self::assertSame(InPlaceDatabaseRefusalReason::ProfileMismatch->value, $exception->getCode());
        }
        expect($released)->toBeTrue();
    }

    public function test_preserves_an_existing_logical_session_lock_while_proving_and_cleaning_up_its_own_challenge(): void
    {
        ['admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $pdo = $admin->getPdo();
        $name = 'capell-fixture-' . bin2hex(random_bytes(16));
        $acquire = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $acquire->execute([$name]);
        expect((string) $acquire->fetchColumn())->toBe('1');
        $owner = (string) InPlaceMariaDbFixture::scalar($pdo, 'SELECT CONNECTION_ID()');
        try {
            InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
            $observe = $pdo->prepare('SELECT IS_USED_LOCK(?)');
            $observe->execute([$name]);
            expect((string) $observe->fetchColumn())->toBe($owner);
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$name]);
            expect((string) $release->fetchColumn())->toBe('1');
        }
    }

    public function test_refuses_a_copied_internal_connection_name_before_any_import_write(): void
    {
        ['source' => $source, 'admin' => $admin, 'actor' => $actor] = InPlaceMariaDbFixture::create();
        $preview = InPlaceMariaDbFixture::preview(InPlaceMariaDbFixture::key($actor));
        $before = $source->table('settings')->get()->toJson();
        config(['database.connections.inplace_writer.name' => DB::getDefaultConnection()]);
        DB::purge('inplace_writer');
        try {
            expect(InPlaceMariaDbFixture::refuse(InPlaceMariaDbFixture::executeOptions(InPlaceMariaDbFixture::key($actor), $preview['write_plan_digest']), 'profile_database_mismatch'))->toBe(1)
                ->and($admin->table('capell_import_sessions')->count())->toBe(0)
                ->and($admin->table('capell_settings')->count())->toBe(0)
                ->and($source->table('settings')->get()->toJson())->toBe($before);
        } finally {
            config(['database.connections.inplace_writer.name' => null]);
            DB::purge('inplace_writer');
        }
    }
}
