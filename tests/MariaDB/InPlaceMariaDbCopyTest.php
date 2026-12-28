<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\MariaDB;

use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbCopy;
use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class InPlaceMariaDbCopyTest extends InPlaceMariaDbTestCase
{
    public function test_the_copy_put_back_before_a_test_is_the_database_the_migrations_built(): void
    {
        $copy = self::migratedCopy();
        foreach (['TABLES', 'COLUMNS', 'STATISTICS', 'KEY_COLUMN_USAGE', 'REFERENTIAL_CONSTRAINTS', 'ROWS'] as $part) {
            $this->assertNotSame([], $copy->built[$part], $part);
        }

        // What an earlier test leaves behind must be gone: a table of its own, a changed column and a row.
        Schema::create('left_behind', static fn ($table) => $table->id());
        Schema::table('settings', static fn ($table) => $table->string('left_behind')->nullable());
        DB::table('settings')->insert(['id' => 1, 'key' => 'left', 'type' => 'text', 'group' => 'behind']);
        $this->assertNotSame($copy->built, InPlaceMariaDbCopy::describe(DB::connection()));

        $copy->load(DB::connection());

        $restored = InPlaceMariaDbCopy::describe(DB::connection());
        foreach ($copy->built as $part => $lines) {
            $this->assertSame([[], []], [array_values(array_diff($lines, $restored[$part])), array_values(array_diff($restored[$part], $lines))], $part);
        }

        $this->assertSame($copy->built, $restored);
        $this->assertSame(1, data_get(DB::selectOne('SELECT @@SESSION.foreign_key_checks AS checks'), 'checks'));
    }

    public function test_the_migrations_run_once_and_not_again_for_a_later_test(): void
    {
        self::migratedCopy();

        $this->assertSame(1, self::timesMigrated());
    }
}
