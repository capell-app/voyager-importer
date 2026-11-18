<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Actions\ApplyVoyagerResourceMetadataAction;
use Capell\VoyagerImporter\Console\MakeVoyagerResourceCommand;
use Capell\VoyagerImporter\Support\CaptureFilamentResourceCommand;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Capell\VoyagerImporter\Tests\Fixtures\WidgetModel;
use Illuminate\Support\Facades\Artisan;

it('refuses core BREADs and custom BREADs without a local application model', function (): void {
    $db = VoyagerFixture::load('1.8.0');
    config(['database.default' => 'voyager_fixture']);
    Artisan::registerCommand(resolve(MakeVoyagerResourceCommand::class));
    expect(Artisan::call('voyager-importer:make-resource', ['data_type' => 'users']))->toBe(1)
        ->and(Artisan::output())->toContain('core BREADs');
    expect(Artisan::call('voyager-importer:make-resource', ['data_type' => 'widgets']))->toBe(1)
        ->and(Artisan::output())->toContain('existing application model');
});

it('does not invoke the generator when the selected source connection is unknown', function (): void {
    $generated = false;
    app()->bind(CaptureFilamentResourceCommand::class, function () use (&$generated): never {
        $generated = true;

        throw new RuntimeException('The generator must not be resolved.');
    });
    Artisan::registerCommand(resolve(MakeVoyagerResourceCommand::class));
    expect(Artisan::call('voyager-importer:make-resource', ['data_type' => 'widgets', '--connection' => 'missing_voyager_source']))->toBe(1)
        ->and(Artisan::output())->toContain('missing_voyager_source is not configured');
    expect($generated)->toBeFalse();
});

it('refuses an explicitly blank source connection before generating a resource', function (?string $connection): void {
    $generated = false;
    app()->bind(CaptureFilamentResourceCommand::class, function () use (&$generated): never {
        $generated = true;

        throw new RuntimeException('The generator must not be resolved.');
    });
    Artisan::registerCommand(resolve(MakeVoyagerResourceCommand::class));
    expect(Artisan::call('voyager-importer:make-resource', ['data_type' => 'widgets', '--connection' => $connection]))->toBe(1)
        ->and($generated)->toBeFalse();
})->with([null, '', ' ']);

it('does not generate files when source BREAD rows cannot be read', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    class_alias(WidgetModel::class, 'App\\Models\\IncompleteVoyagerWidget');
    $source->table('data_types')->where('name', 'widgets')->update(['model_name' => 'App\\Models\\IncompleteVoyagerWidget']);
    $source->statement('DROP TABLE data_rows');
    $generated = false;
    app()->bind(CaptureFilamentResourceCommand::class, function () use (&$generated): never {
        $generated = true;

        throw new RuntimeException('The generator must not be resolved.');
    });
    Artisan::registerCommand(resolve(MakeVoyagerResourceCommand::class));
    expect(Artisan::call('voyager-importer:make-resource', ['data_type' => 'widgets', '--connection' => 'voyager_fixture']))->toBe(1)
        ->and(Artisan::output())->toContain('has no Voyager BREAD tables');
    expect($generated)->toBeFalse();
});

it('refuses a default connection without Voyager BREAD tables instead of reading the destination', function (): void {
    $generated = false;
    app()->bind(CaptureFilamentResourceCommand::class, function () use (&$generated): never {
        $generated = true;

        throw new RuntimeException('The generator must not be resolved.');
    });
    Artisan::registerCommand(resolve(MakeVoyagerResourceCommand::class));
    expect(Artisan::call('voyager-importer:make-resource', ['data_type' => 'widgets']))->toBe(1)
        ->and(Artisan::output())->toContain('has no Voyager BREAD tables')
        ->and($generated)->toBeFalse();
});

it('applies labels, visibility and belongsTo relationships to the generated resource source', function (): void {
    $source = <<<'PHP'
        TextInput::make('title'),
        TextInput::make('internal'),
        Select::make('owner_id'),
        TextColumn::make('title'),
        TextColumn::make('internal'),
        PHP;
    $rows = [
        (object) ['field' => 'title', 'type' => 'text', 'display_name' => "Owner's Title", 'browse' => 1, 'read' => 1, 'edit' => 1, 'add' => 1, 'details' => null],
        (object) ['field' => 'internal', 'type' => 'text', 'display_name' => 'Internal', 'browse' => 0, 'read' => 1, 'edit' => 1, 'add' => 0, 'details' => null],
        (object) ['field' => 'widget_belongsto_user_relationship', 'type' => 'relationship', 'display_name' => 'Owner', 'browse' => 1, 'read' => 1, 'edit' => 1, 'add' => 1, 'details' => '{"model":"App\\\\Models\\\\User","type":"belongsTo","column":"owner_id","label":"name"}'],
        (object) ['field' => 'tags', 'type' => 'relationship', 'display_name' => 'Tags', 'browse' => 1, 'read' => 1, 'edit' => 1, 'add' => 1, 'details' => '{"model":"App\\\\Models\\\\Tag","type":"belongsToMany","column":"id"}'],
        (object) ['field' => 'missing', 'type' => 'text', 'display_name' => 'Missing', 'browse' => 1, 'read' => 1, 'edit' => 1, 'add' => 1, 'details' => null],
    ];

    $result = (new ApplyVoyagerResourceMetadataAction)->handle($source, $rows);

    expect($result['source'])
        ->toContain("TextInput::make('title')\n->label('Owner\\'s Title')")
        ->toContain("TextInput::make('internal')\n->label('Internal')\n->hiddenOn('create')")
        ->toContain("TextColumn::make('internal')\n->label('Internal')\n->visible(false)")
        ->toContain("Select::make('owner_id')\n->relationship('owner', 'name')")
        ->and($result['applied'])->toBe(3)
        ->and($result['unapplied'])->toBe(['tags', 'missing']);
});

it('does not duplicate an existing generated relationship and still reports it as applied', function (): void {
    $source = "Select::make('owner_id')->relationship('owner', 'name'),\n";
    $rows = [(object) [
        'field' => 'widget_belongsto_user_relationship', 'type' => 'relationship', 'display_name' => 'Owner',
        'browse' => 1, 'read' => 1, 'edit' => 1, 'add' => 1,
        'details' => '{"type":"belongsTo","column":"owner_id","label":"name"}',
    ]];
    $result = (new ApplyVoyagerResourceMetadataAction)->handle($source, $rows);
    expect(substr_count($result['source'], '->relationship('))->toBe(1)
        ->and($result['applied'])->toBe(1)
        ->and($result['unapplied'])->toBeEmpty();
});

it('treats hostile BREAD metadata as data, never as PHP', function (): void {
    $source = "Select::make('owner_id'),\nTextInput::make('title'),\n";
    $rows = [
        (object) ['field' => 'title', 'type' => 'text', 'display_name' => 'full $0 name\\', 'browse' => 1, 'read' => 1, 'edit' => 1, 'add' => 1, 'details' => null],
        (object) ['field' => 'x', 'type' => 'relationship', 'display_name' => 'X', 'browse' => 1, 'read' => 1, 'edit' => 1, 'add' => 1, 'details' => '{"type":"belongsTo","column":"owner_id\') . system(\'id\') . (\'","label":"name"}'],
        (object) ['field' => 'y', 'type' => 'relationship', 'display_name' => 'Y', 'browse' => 1, 'read' => 1, 'edit' => 1, 'add' => 1, 'details' => '{"type":"belongsTo","column":"owner_id","label":"name\') . system(\'id\') . (\'"}'],
    ];

    $result = (new ApplyVoyagerResourceMetadataAction)->handle($source, $rows);

    expect($result['source'])->not->toContain('system(')
        ->and($result['source'])->toContain("->label('full \$0 name\\\\')")
        ->and($result['source'])->toContain("->relationship('owner', 'name')")
        ->and($result['unapplied'])->toContain('x');
    expect(token_get_all('<?php ' . $result['source']))->not->toBeEmpty();
});
