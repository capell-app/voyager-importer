<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Tests\Fixtures\InPlaceMariaDbFixture;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();
        if ($connection->getDatabaseName() !== InPlaceMariaDbFixture::environment()->database || config('capell.database.table_prefix') !== 'capell_') {
            throw new RuntimeException('The in-place fixture migration requires its owned disposable database and prefix.');
        }
        $schema = $connection->getSchemaBuilder();
        // Reuse the supported harness's actual Spatie schema, then add only synthetic Voyager source data.
        $schema->rename('settings', 'capell_settings');
        $schema->create('settings', static function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->string('key');
            $table->text('value')->nullable();
            $table->string('type');
            $table->string('group');
        });
    }

    public function down(): void
    {
        $schema = DB::connection()->getSchemaBuilder();
        $schema->drop('settings');
        $schema->rename('capell_settings', 'settings');
    }
};
