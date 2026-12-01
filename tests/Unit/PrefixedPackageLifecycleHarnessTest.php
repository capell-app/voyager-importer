<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Package suites migrate an ordered workspace whose copies are recorded under 2000_01_01_* names, so Core's own
// lifecycle migrations look unrecorded by their vendor names. The shared harness must therefore find the lifecycle
// tables by their resolved name: under a table prefix a bare name misses them and the harness creates them again.
it('finds the prefixed extension lifecycle tables the package workspace already migrated instead of migrating them again', function (): void {
    $previous = DB::getDefaultConnection();
    config()->set('database.connections.prefixed_lifecycle', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]);
    config()->set('capell.database.table_prefix', 'capell_');
    DB::setDefaultConnection('prefixed_lifecycle');

    try {
        expect(Artisan::call('migrate', ['--path' => $this->orderedMigrationWorkspacePath(), '--realpath' => true, '--force' => true]))->toBe(0)
            ->and(Schema::hasTable(TableName::resolve('capell_extensions')))->toBeTrue();

        $this->setUpRecordsInstalledPackageLifecycles();

        expect(Schema::hasTable('capell_extensions'))->toBeFalse()
            ->and(DB::table(TableName::resolve('capell_extensions'))->where('composer_name', 'capell-app/voyager-importer')->exists())->toBeTrue();
    } finally {
        DB::setDefaultConnection($previous);
        DB::purge('prefixed_lifecycle');
    }
});
