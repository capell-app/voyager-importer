<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

it('imports the Voyager fixture into its own site and opens the session and the pages list without duplicates', function (): void {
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

    Page::factory()->create(['site_id' => $site->id, 'name' => 'Existing demo page']);
    require dirname(__DIR__, 4) . '/workbench/routes/screenshot-fixtures-real-admin.php';

    $this->get('/screenshot-fixtures/voyager-importer/session')->assertRedirect();
    $session = ImportSession::query()->sole();
    $fixtureSite = Site::query()->where('name', 'Riverside Workshops')->sole();
    expect($session->status)->toBe(ImportSessionStatus::Completed)
        ->and($session->source_environment)->toBe('voyager-db')
        ->and($session->user_id)->toBe($actor->id)
        ->and($session->target_id)->toBe($fixtureSite->id)
        ->and($fixtureSite->id)->not->toBe($site->id)
        ->and(data_get($session->result_summary, 'entities.pages.created'))->toBe(2)
        ->and(Page::query()->where('site_id', $fixtureSite->id)->orderBy('name')->pluck('name')->all())->toBe(['Venue and access', 'Workshop programme']);

    // The listing's SEO overview counts every page on the site: each needs a 30 to 70 character meta title and a description.
    $translations = Translation::query()->where('translatable_type', (new Page)->getMorphClass())
        ->whereIn('translatable_id', Page::query()->where('site_id', $fixtureSite->id)->select('id'))->get();
    expect($translations)->toHaveCount(2);
    foreach ($translations as $translation) {
        expect(mb_strlen($translation->meta_title))->toBeGreaterThanOrEqual(30)->toBeLessThanOrEqual(70)
            ->and(data_get($translation->meta, 'description'))->toBeString()->not->toBe('');
    }

    $this->get('/screenshot-fixtures/voyager-importer/page')
        ->assertRedirect('/admin/pages?site=' . $fixtureSite->id);

    $sessionKey = $session->getRouteKey();
    throw_unless(is_int($sessionKey), RuntimeException::class, 'Expected an integer import session key.');
    $this->get('/screenshot-fixtures/voyager-importer/session')
        ->assertRedirect('/admin/migration-assistant/import-sessions/' . $sessionKey);
    expect(ImportSession::query()->count())->toBe(1)
        ->and(Site::query()->where('name', 'Riverside Workshops')->count())->toBe(1)
        ->and(Page::query()->where('site_id', $fixtureSite->id)->count())->toBe(2);
    Http::assertNothingSent();
});
