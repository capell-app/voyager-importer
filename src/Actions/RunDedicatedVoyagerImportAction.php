<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\MigrationAssistant\Actions\AssertDedicatedImportProcessAction;
use Capell\MigrationAssistant\Actions\InspectDatabaseImportWritePlanAction;
use Capell\MigrationAssistant\Actions\RegisterDatabaseSourceLabelAction;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\DatabaseImportWriteGuard;
use Capell\VoyagerImporter\Bridges\VoyagerBlogBridge;
use Capell\VoyagerImporter\Bridges\VoyagerHtmlCacheBridge;
use Capell\VoyagerImporter\Bridges\VoyagerNavigationBridge;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Support\VoyagerDbImportExecutor;
use Illuminate\Support\Facades\DB;

final class RunDedicatedVoyagerImportAction
{
    /** @return array<string, mixed> */
    public function handle(string $label, ?int $actorId, VoyagerImportOptions $options, bool $execute, ?string $digest, ?string $sessionUuid): array
    {
        $reader = config('voyager-importer.in_place.reader_connection');
        $writer = config('voyager-importer.in_place.writer_connection');
        $inspector = config('voyager-importer.in_place.inspector_connection');
        if (! is_string($reader) || ! is_string($writer) || ! is_string($inspector) || resolve(VoyagerContributorRegistry::class)->all() !== [] || array_diff($options->only, ['settings', 'users', 'pages', 'posts', 'translations', 'menus', 'redirects', 'media']) !== []) {
            throw InPlaceDatabaseRefusalReason::Unsupported->exception('Dedicated imports require planned built-in entities; contributor callbacks and role pivots are not yet supported.');
        }
        app()->singletonIf(AssertDedicatedImportProcessAction::class);
        resolve(AssertDedicatedImportProcessAction::class)->handle($inspector, $reader, $writer);
        DatabaseImportWriteGuard::fresh($reader, $writer, dedicatedProcess: true);
        $siteOwned = array_intersect($options->only, ['pages', 'posts', 'translations', 'menus', 'redirects', 'media']) !== [];
        if (($siteOwned && $options->siteId === null) || ($siteOwned && array_intersect($options->only, ['users', 'settings']) !== [])) {
            throw InPlaceDatabaseRefusalReason::Unsupported->exception('Site entities need one target site and a separate session from global entities.');
        }
        $classes = [];
        if (in_array('settings', $options->only, true) || $options->only === ['users']) {
            $classes[] = resolve(ResolveInPlaceVoyagerSettingsTargetAction::class)->handle($writer);
        }
        if (array_intersect($options->only, ['pages', 'posts', 'translations']) !== []) {
            array_push($classes, Page::class, Translation::class, PageUrl::class, ContentGraphEdge::class);
        }
        if (in_array('posts', $options->only, true)) {
            $articleClass = VoyagerBlogBridge::articleClass();
            if ($articleClass !== null) {
                $classes[] = $articleClass;
            } else {
                throw InPlaceDatabaseRefusalReason::Unsupported->exception('Importing posts needs the Blog package.');
            }
        }
        if (in_array('menus', $options->only, true)) {
            $navigationClass = VoyagerNavigationBridge::navigationClass();
            if ($navigationClass !== null) {
                $classes[] = $navigationClass;
            } else {
                throw InPlaceDatabaseRefusalReason::Unsupported->exception('Importing menus needs the Navigation package.');
            }
        }
        if (in_array('redirects', $options->only, true)) {
            $classes[] = PageUrl::class;
        }
        if (in_array('media', $options->only, true)) {
            $classes[] = Media::class;
        }
        $staleUrlClass = VoyagerHtmlCacheBridge::staleUrlClass();
        if ($staleUrlClass !== null) {
            $classes[] = $staleUrlClass;
        }
        $classes = array_values(array_unique($classes));
        $keys = ['capell.database', 'capell.roles.super_admin', 'filament-shield.super_admin.name', 'auth.defaults.guard', 'permission.models', 'settings.default_repository', 'settings.repositories', 'auth.providers.users.model', 'permission.table_names', 'permission.column_names', 'permission.teams', 'voyager-importer.in_place', 'migration-assistant.rollback_targets', 'database.default', 'queue.default', 'cache.default', 'session.driver', 'html-cache'];
        if (array_intersect($options->only, ['media', 'pages', 'posts', 'translations']) !== []) {
            $keys[] = 'filesystems';
        }
        $tables = [];
        $candidates = $siteOwned ? ['users', 'settings', 'pages', 'posts', 'articles', 'page_media', 'translations', 'menus', 'menu_items', 'redirects'] : array_values(array_intersect(['settings', 'users'], $options->only));
        foreach ($candidates as $table) {
            if (DB::connection($reader)->getSchemaBuilder()->hasTable($table)) {
                $tables[] = $table;
            }
        }
        if ($tables === []) {
            throw InPlaceDatabaseRefusalReason::Unsupported->exception('No source tables exist for the selected entities.');
        }
        $physical = array_map(static fn (string $table): string => DB::connection($reader)->getTablePrefix() . $table, $tables);
        $plan = resolve(InspectDatabaseImportWritePlanAction::class)->handle($inspector, $reader, $writer, $classes, $keys, 'dedicated-process', $physical);
        $source = DatabaseSourceManifest::preview($reader, $tables, $label, $plan);
        if (! $execute) {
            $counts = [];
            foreach ($tables as $table) {
                $counts[$table] = DB::connection($reader)->table($table)->count();
            }

            return ['planned' => $counts, 'write_plan' => $plan->toArray(), 'write_plan_digest' => $plan->digest()];
        }
        if ($sessionUuid === null && ($digest === null || ! hash_equals($plan->digest(), $digest))) {
            throw InPlaceDatabaseRefusalReason::Digest->exception('Execute requires the unchanged dedicated-process write-plan digest from preview.');
        }

        return $plan->within(function () use ($plan, $source, $label, $actorId, $options, $sessionUuid, $siteOwned): array {
            if ($sessionUuid === null) {
                resolve(RegisterDatabaseSourceLabelAction::class)->handle($label, $plan->readerConnection, false, false, $plan->writerConnection);
                $session = ImportSession::query()->create(['source_environment' => 'voyager-db', 'kind' => ImportSessionKind::SiteImport, 'status' => ImportSessionStatus::Running, 'user_id' => $actorId, 'target_type' => $siteOwned ? 'site' : null, 'target_id' => $siteOwned ? $options->siteId : null, 'manifest' => $source->toArray(), 'resolution_map' => $options->toArray()]);
            } else {
                $session = ImportSession::query()->where('uuid', $sessionUuid)->where('source_environment', 'voyager-db')->lockForUpdate()->firstOrFail();
                $saved = DatabaseSourceManifest::fromArray(is_array($session->manifest) ? $session->manifest : []);
                if ($saved->writePlan === null || ! hash_equals($saved->writePlan->digest(), $plan->digest()) || $saved->sourceLabel !== $label || ! in_array($session->status, [ImportSessionStatus::Validated, ImportSessionStatus::Failed], true)) {
                    throw InPlaceDatabaseRefusalReason::PlanChanged->exception('The saved dedicated-process session or physical plan changed.');
                }
                $session->forceFill(['status' => ImportSessionStatus::Running])->save();
            }
            resolve(VoyagerDbImportExecutor::class)->execute($session);

            return ['session' => $session->uuid, ...(is_array($session->result_summary) ? $session->result_summary : [])];
        });
    }
}
