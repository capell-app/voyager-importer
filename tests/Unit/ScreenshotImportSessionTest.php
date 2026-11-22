<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

it('opens the real completed Voyager session without importing duplicate fixture pages', function (): void {
    $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
    $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    $this->beforeApplicationDestroyed(static function () use ($fixture, $path): void {
        putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
        putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
    });

    Notification::fake();
    Http::preventStrayRequests();
    $this->fakeMigrationAssistantLocalStorage();
    Role::findOrCreate('super_admin', 'web');
    $actor = User::factory()->create(['email' => 'admin@example.com'])->assignRole('super_admin');
    $this->actingAs($actor);
    $site = Site::factory()->create(['default' => true]);
    Layout::factory()->create(['site_id' => $site->id, 'default' => true]);
    Blueprint::factory()->page()->default()->create();
    require dirname(__DIR__, 4) . '/workbench/routes/screenshot-fixtures-real-admin.php';

    $this->get('/screenshot-fixtures/voyager-importer/session')->assertRedirect();
    $session = ImportSession::query()->sole();
    expect($session->status)->toBe(ImportSessionStatus::Completed)
        ->and($session->source_environment)->toBe('voyager-db')
        ->and($session->user_id)->toBe($actor->id)
        ->and($session->target_id)->toBe($site->id)
        ->and(data_get($session->result_summary, 'entities.pages.created'))->toBe(2)
        ->and(Page::query()->where('site_id', $site->id)
            ->whereIn('name', ['Workshop programme', 'Venue and access'])->count())->toBe(2);

    $sessionKey = $session->getRouteKey();
    throw_unless(is_int($sessionKey), RuntimeException::class, 'Expected an integer import session key.');
    $this->get('/screenshot-fixtures/voyager-importer/session')
        ->assertRedirect('/admin/migration-assistant/import-sessions/' . $sessionKey);
    expect(ImportSession::query()->count())->toBe(1)
        ->and(Page::query()->where('site_id', $site->id)
            ->whereIn('name', ['Workshop programme', 'Venue and access'])->count())->toBe(2);
    Http::assertNothingSent();
});
