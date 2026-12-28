<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Illuminate\Database\Connection;
use RuntimeException;

/**
 * The freshly migrated database of the in-place suite, kept in this process and put back before each later test.
 *
 * Running every migration takes minutes on a real server, and these tests cannot wrap themselves in a transaction. The copy
 * holds the server's own table definitions and the rows the migrations wrote. It is never stored, so it cannot outlive a
 * change to a migration, and it never touches accounts or their rights.
 */
final readonly class InPlaceMariaDbCopy
{
    /**
     * @param  array<string, string>  $definitions
     * @param  array<string, list<array<string, mixed>>>  $rows
     * @param  array<string, list<string>>  $built  what {@see describe()} said about the database the migrations built
     */
    private function __construct(private array $definitions, private array $rows, public array $built) {}

    public static function take(Connection $connection): self
    {
        self::assertDisposable($connection);
        $definitions = [];
        $rows = [];
        foreach (self::tables($connection) as $table) {
            $definitions[$table] = self::text($connection->selectOne(sprintf('SHOW CREATE TABLE `%s`', $table)), 'Create Table');
            $columns = array_map(
                static fn (object $column): string => '`' . self::text($column, 'name') . '`',
                $connection->select("SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_GENERATED = 'NEVER' ORDER BY ORDINAL_POSITION", [$table]),
            );
            $rows[$table] = array_map(self::values(...), array_values($connection->select(sprintf('SELECT %s FROM `%s`', implode(', ', $columns), $table))));
        }

        return new self($definitions, $rows, self::describe($connection));
    }

    /**
     * Everything the server's catalogue says about the database, with the number and checksum of the rows of each table.
     *
     * @return array<string, list<string>>
     */
    public static function describe(Connection $connection): array
    {
        $description = [];
        foreach ([
            'TABLES' => 'TABLE_NAME, TABLE_TYPE, ENGINE, ROW_FORMAT, AUTO_INCREMENT, TABLE_COLLATION, CREATE_OPTIONS, TABLE_COMMENT',
            'COLUMNS' => 'TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, COLUMN_DEFAULT, IS_NULLABLE, COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_KEY, EXTRA, COLUMN_COMMENT, IS_GENERATED, GENERATION_EXPRESSION',
            'STATISTICS' => 'TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, COLLATION, SUB_PART, NULLABLE, INDEX_TYPE',
            'KEY_COLUMN_USAGE' => 'TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION, COLUMN_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME',
            'REFERENTIAL_CONSTRAINTS' => 'TABLE_NAME, CONSTRAINT_NAME, UNIQUE_CONSTRAINT_NAME, REFERENCED_TABLE_NAME, MATCH_OPTION, UPDATE_RULE, DELETE_RULE',
            'CHECK_CONSTRAINTS' => 'TABLE_NAME, CONSTRAINT_NAME, LEVEL, CHECK_CLAUSE',
            'TRIGGERS' => 'EVENT_OBJECT_TABLE, TRIGGER_NAME, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT',
            'ROUTINES' => 'ROUTINE_TYPE, ROUTINE_NAME, ROUTINE_DEFINITION',
            'EVENTS' => 'EVENT_NAME, EVENT_DEFINITION',
        ] as $catalogue => $columns) {
            $schema = match ($catalogue) {
                'REFERENTIAL_CONSTRAINTS', 'CHECK_CONSTRAINTS' => 'CONSTRAINT_SCHEMA',
                'TRIGGERS' => 'TRIGGER_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA', default => 'TABLE_SCHEMA',
            };
            $lines = array_map(
                static fn (object $row): string => json_encode(array_values((array) $row), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                array_values($connection->select(sprintf('SELECT %s FROM information_schema.%s WHERE %s = DATABASE()', $columns, $catalogue, $schema))),
            );
            sort($lines);
            $description[$catalogue] = $lines;
        }

        $description['ROWS'] = array_map(static fn (string $table): string => sprintf(
            '%s: %s rows, checksum %s',
            $table,
            self::text($connection->selectOne(sprintf('SELECT COUNT(*) AS total FROM `%s`', $table)), 'total'),
            self::text($connection->selectOne(sprintf('CHECKSUM TABLE `%s` EXTENDED', $table)), 'Checksum'),
        ), self::tables($connection));

        return $description;
    }

    public function load(Connection $connection): void
    {
        self::assertDisposable($connection);
        $connection->getSchemaBuilder()->dropAllViews();
        $connection->getSchemaBuilder()->dropAllTables();
        $connection->statement('SET SESSION foreign_key_checks = 0');
        try {
            foreach ($this->definitions as $definition) {
                $connection->getPdo()->exec($definition);
            }

            foreach ($this->rows as $table => $rows) {
                foreach (array_chunk($rows, 200) as $chunk) {
                    $connection->table($table)->insert($chunk);
                }
            }
        } finally {
            $connection->statement('SET SESSION foreign_key_checks = 1');
        }
    }

    /** @return list<string> */
    private static function tables(Connection $connection): array
    {
        return array_values(array_map(
            static fn (object $table): string => self::text($table, 'name'),
            $connection->select("SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"),
        ));
    }

    /** The same rule as the suite's own guard, asked of the server: only the disposable test database is copied or dropped. */
    private static function assertDisposable(Connection $connection): void
    {
        $database = self::text($connection->selectOne('SELECT DATABASE() AS name'), 'name');
        if ($database !== InPlaceMariaDbFixture::environment()->database || preg_match('/\Acapell_test_[a-z0-9_]+_test\z/D', $database) !== 1) {
            throw new RuntimeException('The copy of the in-place MariaDB suite belongs in its own disposable test database only.');
        }
    }

    /** @return array<string, mixed> */
    private static function values(object $row): array
    {
        $values = [];
        foreach (get_object_vars($row) as $column => $value) {
            $values[(string) $column] = $value;
        }

        return $values;
    }

    private static function text(mixed $row, string $field): string
    {
        $value = data_get($row, $field);
        if (! is_string($value) && ! is_int($value)) {
            throw new RuntimeException(sprintf('MariaDB gave no %s.', $field));
        }

        return (string) $value;
    }
}
