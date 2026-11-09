<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('keeps synthetic setting secrets out of output logs and stored import reports', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $firstSecret = 'synthetic-secret-value';
    $secondSecret = 'synthetic-second-secret-value';
    $messages = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $message) use (&$messages): void {
        $messages[] = ['message' => $message->message, 'context' => $message->context];
    });
    $options = ['--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--connection' => 'voyager_fixture', '--only' => 'settings', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $firstOutput = Artisan::output();
    $source->table('settings')->where('id', 1)->update(['value' => $secondSecret]);
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    $secondOutput = Artisan::output();
    $reports = DB::table('import_rollback_reports')->get()->toArray();
    $sessions = DB::table('import_sessions')->get()->toArray();
    $evidence = json_encode([$firstOutput, $secondOutput, $messages, $reports, $sessions], JSON_THROW_ON_ERROR);
    expect($evidence)->not->toContain($firstSecret)->not->toContain($secondSecret)
        ->and(DB::table('import_rollback_reports')->count())->toBe(2);
});
