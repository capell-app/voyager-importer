<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Actions\DetectVoyagerSchemaAction;
use Capell\VoyagerImporter\Actions\InventoryVoyagerAction;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

it('detects the schema and reports the inventory without secrets', function (string $fixture, bool $groups): void {
    $db = VoyagerFixture::load($fixture);
    $schema = (new DetectVoyagerSchemaAction)->handle($db);
    expect($schema->settingsGroup)->toBeTrue()->and($schema->menuItemParameters)->toBeTrue()
        ->and($schema->dataTypeDetails)->toBeTrue()->and($schema->userRoles)->toBeTrue()
        ->and($schema->permissionGroups)->toBe($groups);
    $report = (new InventoryVoyagerAction)->handle($db);
    if ($fixture !== 'lsp-schema') {
        expect(data_get($report, 'breads.0.relationships'))->toBe(1)
            ->and(data_get($report, 'breads.0.relationship_rows.0.type'))->toBe('belongsTo')
            ->and(data_get($report, 'breads.0.relationship_rows.0.table'))->toBe('users')
            ->and(data_get($report, 'settings.0.key'))->toBe('[redacted]')
            ->and(data_get($report, 'unsupported.0.reason'))->not->toBeEmpty();
    }

    foreach ([false, true] as $json) {
        expect(Artisan::call('voyager-importer:inventory', ['--connection' => 'voyager_fixture', '--json' => $json]))->toBe(0);
        $output = Artisan::output();
        expect($output)->not->toContain('synthetic-secret-value')->not->toContain('admin.google_oauth_token');
        if ($json) {
            expect(json_decode($output, true, flags: JSON_THROW_ON_ERROR))->toHaveKey('unsupported');
        } else {
            expect($output)->toContain('Unsupported');
        }
    }
})->with([['1.4.3', false], ['1.6.0', false], ['1.8.0', false], ['lsp-fork', true], ['lsp-schema', true]]);

it('warns on stderr that an inventory without a connection describes the application database', function (): void {
    VoyagerFixture::load('1.8.0');
    $errorStream = fopen('php://memory', 'w+b');
    $outputStream = fopen('php://memory', 'w+b');
    assert(is_resource($errorStream) && is_resource($outputStream));
    $error = new StreamOutput($errorStream);
    $output = new class($outputStream, $error) extends StreamOutput implements ConsoleOutputInterface
    {
        public function __construct(mixed $stream, private OutputInterface $error)
        {
            parent::__construct($stream);
        }

        public function getErrorOutput(): OutputInterface
        {
            return $this->error;
        }

        public function setErrorOutput(OutputInterface $error): void
        {
            $this->error = $error;
        }

        public function section(): ConsoleSectionOutput
        {
            throw new LogicException('Sections are not used.');
        }
    };
    $read = static function (StreamOutput $stream): string {
        rewind($stream->getStream());

        return (string) stream_get_contents($stream->getStream());
    };

    expect(Artisan::call('voyager-importer:inventory', ['--json' => true], $output))->toBe(0)
        ->and(json_decode($read($output), true, flags: JSON_THROW_ON_ERROR))->toBeArray()
        ->and($read($error))->toContain('--connection');

    expect(Artisan::call('voyager-importer:inventory', ['--connection' => 'voyager_fixture']))->toBe(0)
        ->and(Artisan::output())->not->toContain('--connection');
});

it("skips a settings table that is not Voyager's", function (): void {
    $db = VoyagerFixture::load('1.8.0');
    $db->getSchemaBuilder()->drop('settings');
    $db->getSchemaBuilder()->create('settings', function ($table): void {
        $table->id();
        $table->string('group');
        $table->string('name');
        $table->json('payload');
    });
    $db->table('settings')->insert(['group' => 'general', 'name' => 'site_name', 'payload' => '"Capell"']);

    expect((new InventoryVoyagerAction)->handle($db)['settings'])->toBe([]);
});
