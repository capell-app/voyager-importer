<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Console;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Actions\ClaimImportSessionForExecutionAction;
use Capell\MigrationAssistant\Actions\RegisterDatabaseSourceLabelAction;
use Capell\MigrationAssistant\Actions\RunDedicatedImportProcessAction;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Enums\ImportSessionKind;
use Capell\MigrationAssistant\Enums\ImportSessionStatus;
use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;
use Capell\MigrationAssistant\Exceptions\DatabaseImportFailureException;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Exceptions\MissingDatabaseSourceLabelException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\SafeFailureCause;
use Capell\VoyagerImporter\Actions\DetectVoyagerNavigationConflictsAction;
use Capell\VoyagerImporter\Actions\DetectVoyagerUnmappedColumnsAction;
use Capell\VoyagerImporter\Actions\DetectVoyagerUnmappedLocalesAction;
use Capell\VoyagerImporter\Actions\DetectVoyagerUrlConflictsAction;
use Capell\VoyagerImporter\Actions\PreviewVoyagerAction;
use Capell\VoyagerImporter\Actions\ResolveVoyagerLayoutTargetsAction;
use Capell\VoyagerImporter\Actions\ResolveVoyagerPackageSkipsAction;
use Capell\VoyagerImporter\Actions\RunDedicatedVoyagerImportAction;
use Capell\VoyagerImporter\Actions\RunInPlaceVoyagerSettingsAction;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Capell\VoyagerImporter\Support\VoyagerContributorRegistry;
use Capell\VoyagerImporter\Support\VoyagerDbImportExecutor;
use Capell\VoyagerImporter\Support\VoyagerLegacySourceKeyException;
use Capell\VoyagerImporter\Support\VoyagerMediaReferences;
use Capell\VoyagerImporter\Support\VoyagerRoleSafety;
use Capell\VoyagerImporter\Support\VoyagerSourceRowException;
use Capell\VoyagerImporter\Support\VoyagerUrlConflicts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Override;
use Symfony\Component\Process\Process;
use Throwable;

final class ImportVoyagerCommand extends Command
{
    /** Valued options the dedicated child receives exactly as given. */
    private const array FORWARDED_VALUES = ['write-plan-digest', 'connection', 'source-label', 'only', 'site-id', 'locale-map', 'role-map', 'post-url-prefix', 'actor-id', 'url-conflict', 'page-layout', 'page-blueprint', 'article-layout', 'article-blueprint', 'source-url', 'session'];

    /** Flags the dedicated child receives; it refuses any that in-place imports do not support. */
    private const array FORWARDED_FLAGS = ['repoint-source', 'new-source', 'json', 'publish-from-source-status', 'skip-unmapped', 'execute', 'force'];

    protected $signature = 'voyager-importer:import {--in-place} {--in-place-process} {--dedicated} {--write-plan-digest=} {--connection=} {--source-label=} {--repoint-source} {--new-source} {--json} {--only=} {--site-id=} {--locale-map=} {--role-map=} {--post-url-prefix=} {--actor-id=} {--publish-from-source-status} {--skip-unmapped} {--url-conflict=} {--page-layout=} {--page-blueprint=} {--article-layout=} {--article-blueprint=} {--source-url=} {--session=} {--execute} {--force}';

    #[Override]
    public function getDescription(): string
    {
        return (string) __('capell-voyager-importer::commands.import');
    }

    public function handle(PreviewVoyagerAction $preview): int
    {
        foreach (['site-id', 'actor-id'] as $name) {
            $value = $this->option($name);
            if ($value !== null && (! is_string($value) || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
                $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => $name]));

                return self::FAILURE;
            }
        }

        $selected = $this->option('only');
        $only = is_string($selected) && $selected !== '' ? explode(',', $selected) : [];
        if (array_diff($only, PreviewVoyagerAction::ENTITIES) !== []) {
            $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => 'only']));

            return self::FAILURE;
        }

        $sourceUrl = $this->option('source-url');
        $sourceHost = is_string($sourceUrl) ? VoyagerMediaReferences::hostOf($sourceUrl) : null;
        if ($sourceUrl !== null && $sourceHost === null) {
            $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => 'source-url']));

            return self::FAILURE;
        }

        if ($this->option('in-place')) {
            return $this->handleInPlace($only, $sourceHost);
        }

        if ($this->option('dedicated')) {
            $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => 'dedicated']));

            return self::FAILURE;
        }

        if ($this->option('in-place-process') || $this->option('write-plan-digest') !== null) {
            $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => 'write-plan-digest']));

            return self::FAILURE;
        }

        $localeMap = $this->option('locale-map');
        if ($localeMap !== null && (! is_string($localeMap) || ! preg_match('/^[A-Za-z0-9_-]+=[A-Za-z0-9_-]+(?:,[A-Za-z0-9_-]+=[A-Za-z0-9_-]+)*$/D', $localeMap))) {
            $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => 'locale-map']));

            return self::FAILURE;
        }

        $urlConflict = $this->option('url-conflict') ?? 'fail';
        if (! in_array($urlConflict, ['fail', 'skip'], true)) {
            $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => 'url-conflict']));

            return self::FAILURE;
        }

        foreach (['page-layout', 'page-blueprint', 'article-layout', 'article-blueprint'] as $name) {
            $value = $this->option($name);
            if ($value !== null && (! is_string($value) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,99}\z/D', $value) !== 1)) {
                $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => $name]));

                return self::FAILURE;
            }
        }

        $roleMapOption = $this->option('role-map');
        $roleMap = [];
        if ($roleMapOption !== null) {
            if (! is_string($roleMapOption) || preg_match('/^[A-Za-z0-9_-]+=[A-Za-z0-9_-]+(?:,[A-Za-z0-9_-]+=[A-Za-z0-9_-]+)*$/D', $roleMapOption) !== 1) {
                $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => 'role-map']));

                return self::FAILURE;
            }

            foreach (explode(',', $roleMapOption) as $pair) {
                [$sourceRole, $targetRole] = explode('=', $pair, 2);
                if (isset($roleMap[$sourceRole])) {
                    $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => 'role-map']));

                    return self::FAILURE;
                }

                $roleMap[$sourceRole] = $targetRole;
            }
        }

        $connection = $this->option('connection');
        if ($this->option('execute') && (! is_string($connection) || $connection === '' || $connection === DB::getDefaultConnection())) {
            $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => 'connection']));

            return self::FAILURE;
        }

        $connection = is_string($connection) && $connection !== '' ? $connection : DB::getDefaultConnection();
        $sessionUuid = $this->option('session');
        $sourceLabel = $this->option('source-label');
        if ($this->option('execute') && (! is_string($sourceLabel) || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $sourceLabel) !== 1 || strlen($sourceLabel) > 64)) {
            $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => 'source-label']));

            return self::FAILURE;
        }

        if ($sessionUuid !== null && (! is_string($sessionUuid) || $sessionUuid === '' || ! $this->option('execute') || $selected !== null || $this->option('site-id') !== null || $this->option('actor-id') !== null || $localeMap !== null || $roleMapOption !== null || $this->option('post-url-prefix') !== null || $this->option('url-conflict') !== null || $this->option('page-layout') !== null || $this->option('page-blueprint') !== null || $this->option('article-layout') !== null || $this->option('article-blueprint') !== null || $sourceUrl !== null || $this->option('publish-from-source-status') || $this->option('skip-unmapped') || $this->option('repoint-source') || $this->option('new-source'))) {
            $this->error((string) __('capell-voyager-importer::commands.invalid_option', ['option' => 'session']));

            return self::FAILURE;
        }

        if ($this->option('execute')) {
            if ((app()->environment(['production', 'prod', 'live']) || ! $this->input->isInteractive()) && ! $this->option('force')) {
                $this->error((string) __('capell-voyager-importer::commands.production_force_required'));

                return self::FAILURE;
            }

            if (! $this->option('force') && $this->input->isInteractive() && ! $this->confirm((string) __('capell-voyager-importer::commands.confirm_execute'))) {
                return self::FAILURE;
            }

            $session = null;
            $scopeSkipped = [];
            if ($sessionUuid === null && $preview->isEmpty($preview->handle(DB::connection($connection), $only, $sourceHost))) {
                $this->error((string) __('capell-voyager-importer::commands.nothing_to_import'));

                return self::FAILURE;
            }

            try {
                if (is_string($sessionUuid)) {
                    $session = ImportSession::query()->where('uuid', $sessionUuid)->where('source_environment', 'voyager-db')->firstOrFail();
                    $manifestData = $session->manifest;
                    if (! is_array($manifestData) || DatabaseSourceManifest::fromArray($manifestData)->connection !== $connection || DatabaseSourceManifest::fromArray($manifestData)->sourceLabel !== $sourceLabel) {
                        throw new ImportRefusedException('The source connection does not match the session.');
                    }

                    $options = VoyagerImportOptions::fromArray($session->resolution_map);
                } else {
                    $mappedLocales = [];
                    if (is_string($localeMap)) {
                        foreach (explode(',', $localeMap) as $mapping) {
                            [$sourceLocale, $language] = explode('=', $mapping, 2);
                            if (isset($mappedLocales[$sourceLocale])) {
                                throw new InvalidArgumentException('Duplicate locale mapping.');
                            }

                            $mappedLocales[$sourceLocale] = $language;
                        }
                    }

                    $siteId = $this->option('site-id');
                    $options = VoyagerImportOptions::fromArray([
                        'site_id' => is_string($siteId) ? (int) $siteId : null,
                        'only' => $only,
                        'locale_map' => $mappedLocales,
                        'role_map' => $roleMap,
                        'post_url_prefix' => $this->option('post-url-prefix'),
                        'publish_from_source_status' => (bool) $this->option('publish-from-source-status'),
                        'skip_unmapped' => (bool) $this->option('skip-unmapped'),
                        'repoint_source' => (bool) $this->option('repoint-source'),
                        'new_source' => (bool) $this->option('new-source'),
                        'url_conflict' => $urlConflict,
                        'page_layout' => $this->option('page-layout'),
                        'page_blueprint' => $this->option('page-blueprint'),
                        'article_layout' => $this->option('article-layout'),
                        'article_blueprint' => $this->option('article-blueprint'),
                        'source_host' => $sourceHost,
                    ]);
                }

                if (array_diff($options->only, ['users', 'roles', 'settings', 'media', 'pages', 'posts', 'translations', 'menus', 'redirects', 'tables']) !== []) {
                    $this->error((string) __('capell-voyager-importer::commands.execution_unavailable'));

                    return self::FAILURE;
                }

                $siteOwned = array_intersect($options->only, ['media', 'pages', 'posts', 'translations', 'menus', 'redirects']) !== [] || (in_array('tables', $options->only, true) && $options->siteId !== null);
                if (array_intersect($options->only, ['users', 'roles', 'settings']) !== [] && $siteOwned) {
                    throw new ImportRefusedException('Global and site-owned entities cannot be imported together.');
                }

                if ($session === null) {
                    $tables = array_values(array_filter(['users', 'roles', 'user_roles', 'permissions', 'permission_role', 'settings', 'pages', 'posts', 'articles', 'page_media', 'translations', 'menus', 'menu_items', 'redirects'], static fn (string $table): bool => DB::connection($connection)->getSchemaBuilder()->hasTable($table)));
                    if (in_array('tables', $options->only, true)) {
                        foreach (resolve(VoyagerContributorRegistry::class)->tableImports() as $definition) {
                            if (! DB::connection($connection)->getSchemaBuilder()->hasTable($definition->sourceTable)) {
                                continue;
                            }

                            if ($definition->siteScoped !== ($options->siteId !== null)) {
                                // A session is either global or site-owned, so contributors of the other scope wait for their own run.
                                $scopeSkipped[] = $definition->sourceTable;
                                if (! $this->option('json')) {
                                    $this->warn((string) __('capell-voyager-importer::commands.table_scope_skipped', ['table' => $definition->sourceTable]));
                                }

                                continue;
                            }

                            $tables[] = $definition->sourceTable;
                        }

                        $tables = array_values(array_unique($tables));
                    }

                    if (array_intersect($options->only, ['media', 'pages', 'posts', 'translations', 'menus', 'redirects']) !== [] && $options->siteId === null) {
                        throw new ImportRefusedException('A target site is required.');
                    }

                    if (! is_string($sourceLabel)) {
                        throw new ImportRefusedException('A source label is required.');
                    }

                    $manifest = DatabaseSourceManifest::preview($connection, $tables, $sourceLabel);
                    $actorId = $this->option('actor-id');
                    $session = DB::transaction(static function () use ($sourceLabel, $connection, $options, $actorId, $manifest, $siteOwned): ImportSession {
                        resolve(RegisterDatabaseSourceLabelAction::class)->handle($sourceLabel, $connection, $options->repointSource, $options->newSource);

                        return ImportSession::query()->create([
                            'source_environment' => 'voyager-db',
                            'user_id' => is_string($actorId) ? (int) $actorId : null,
                            'target_type' => $siteOwned ? 'site' : null,
                            'target_id' => $siteOwned ? $options->siteId : null,
                            'kind' => ImportSessionKind::SiteImport,
                            'status' => ImportSessionStatus::Validated,
                            'manifest' => $manifest->toArray(),
                            'resolution_map' => $options->toArray(),
                        ]);
                    });
                }

                $claimed = ClaimImportSessionForExecutionAction::run($session, ImportSessionStatus::Running, [ImportSessionStatus::Validated, ImportSessionStatus::Failed]);
                if (! $claimed instanceof ImportSession) {
                    throw new ImportRefusedException('Import session is not available to execute.');
                }

                $session = $claimed;
                resolve(VoyagerDbImportExecutor::class)->execute($session);
                $summary = $session->result_summary;
                if (! is_array($summary)) {
                    throw new ImportRefusedException('The import did not produce a result.');
                }

                $result = ['session' => $session->uuid, ...$summary, ...($scopeSkipped === [] ? [] : ['skipped_tables' => $scopeSkipped])];
                if ($this->option('json')) {
                    $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
                } else {
                    $this->info((string) __('capell-voyager-importer::commands.execution_completed', ['session' => $session->uuid]));
                    $this->showResult($summary);
                    $warnings = $summary['warnings'] ?? [];
                    if (is_array($warnings)) {
                        foreach ($warnings as $warning) {
                            if (is_string($warning)) {
                                $this->warn($warning);
                            }
                        }
                    }
                }

                return self::SUCCESS;
            } catch (Throwable $exception) {
                $underlying = $exception->getPrevious();
                $detail = $underlying instanceof VoyagerSourceRowException || $underlying instanceof VoyagerLegacySourceKeyException ? $underlying : $exception;
                if (isset($claimed)) {
                    $previous = $detail->getPrevious();
                    $failure = $detail instanceof VoyagerSourceRowException && $previous instanceof Throwable ? $previous : $detail;
                    $recorded = $claimed->refresh()->failure_reason;
                    $reason = is_string($recorded) && $recorded !== '' ? $recorded : $failure::class . ': import_failed (' . SafeFailureCause::describe($failure) . ')';
                    ClaimImportSessionForExecutionAction::run($claimed, ImportSessionStatus::Failed, [ImportSessionStatus::Running], $reason);
                }

                $this->error((string) __('capell-voyager-importer::commands.execution_failed'));
                $this->error((string) __('capell-voyager-importer::commands.execution_cause', ['cause' => $exception instanceof DatabaseImportFailureException && $exception->cause !== null ? $exception->cause : SafeFailureCause::describe($exception)]));
                if ($exception instanceof DatabaseImportFailureException && $exception->context !== null) {
                    $this->error((string) __('capell-voyager-importer::commands.source_row_failed', ['entity' => $exception->context['entity'], 'id' => $exception->context['source_id']]));
                }

                if ($exception instanceof DatabaseImportFailureException && str_starts_with($exception->getMessage(), VoyagerLegacySourceKeyException::class . ':')) {
                    $this->error((string) __('capell-voyager-importer::commands.legacy_source_keys'));
                }

                if ($exception instanceof MissingDatabaseSourceLabelException) {
                    $this->error(MissingDatabaseSourceLabelException::MESSAGE);
                }

                if ($detail instanceof VoyagerSourceRowException) {
                    $this->error((string) __('capell-voyager-importer::commands.source_row_failed', ['entity' => $detail->entity, 'id' => $detail->sourceId]));
                }

                if ($detail instanceof VoyagerLegacySourceKeyException) {
                    $this->error((string) __('capell-voyager-importer::commands.legacy_source_keys'));
                }

                return self::FAILURE;
            }
        }

        $counts = $preview->handle(DB::connection($connection), $only, $sourceHost);
        $refusedRoles = ($only === [] || in_array('roles', $only, true)) ? resolve(VoyagerRoleSafety::class)->refused(DB::connection($connection), $roleMap) : [];
        $previewLocaleMap = [];
        if (is_string($localeMap)) {
            foreach (explode(',', $localeMap) as $mapping) {
                [$sourceLocale, $language] = explode('=', $mapping, 2);
                $previewLocaleMap[$sourceLocale] = $language;
            }
        }

        $siteIdOption = $this->option('site-id');
        $urlConflicts = is_string($siteIdOption) && array_intersect(['pages', 'posts', 'translations'], $only === [] ? ['pages', 'posts', 'translations'] : $only) !== []
            ? resolve(DetectVoyagerUrlConflictsAction::class)->handle(DB::connection($connection), (int) $siteIdOption, is_string($this->option('post-url-prefix')) ? $this->option('post-url-prefix') : null, $only, null, $previewLocaleMap)
            : [];
        $navigationConflicts = is_string($siteIdOption) && array_intersect(['menus'], $only === [] ? ['menus'] : $only) !== []
            ? resolve(DetectVoyagerNavigationConflictsAction::class)->handle(DB::connection($connection), (int) $siteIdOption)
            : [];
        $unmappedColumns = is_string($siteIdOption) && ! $this->option('skip-unmapped') && array_intersect(['pages', 'posts'], $only === [] ? ['pages', 'posts'] : $only) !== []
            ? resolve(DetectVoyagerUnmappedColumnsAction::class)->handle(DB::connection($connection), (int) $siteIdOption, $only)
            : [];
        $unmappedLocales = is_string($siteIdOption) && in_array('translations', $only === [] ? ['translations'] : $only, true)
            ? resolve(DetectVoyagerUnmappedLocalesAction::class)->handle(DB::connection($connection), $previewLocaleMap)
            : [];
        $missingPrerequisites = [];
        $previewSite = is_string($siteIdOption) ? Site::query()->find((int) $siteIdOption) : null;
        if ($previewSite instanceof Site && array_intersect(['pages', 'posts'], $only === [] ? ['pages', 'posts'] : $only) !== []) {
            try {
                $previewOptions = VoyagerImportOptions::fromArray([
                    'only' => $only === [] ? PreviewVoyagerAction::ENTITIES : $only,
                    'page_layout' => $this->option('page-layout'),
                    'page_blueprint' => $this->option('page-blueprint'),
                    'article_layout' => $this->option('article-layout'),
                    'article_blueprint' => $this->option('article-blueprint'),
                ]);
                $missingPrerequisites = resolve(ResolveVoyagerLayoutTargetsAction::class)->missing($previewSite, $previewOptions, $only, CapellCore::isPackageEnabled('capell-app/blog'), array_keys(array_filter($counts, static fn (int $count): bool => $count > 0)));
            } catch (InvalidArgumentException) {
                $missingPrerequisites = [];
            }
        }

        $packageSkips = resolve(ResolveVoyagerPackageSkipsAction::class)->handle($counts);
        if ($this->option('json')) {
            $result = ['planned' => $counts];
            if ($packageSkips !== []) {
                $result['skipped_without_package'] = $packageSkips;
            }

            if ($missingPrerequisites !== []) {
                $result['missing_prerequisites'] = $missingPrerequisites;
            }

            if ($urlConflicts !== []) {
                $result['url_conflicts'] = $urlConflicts;
            }

            if ($navigationConflicts !== []) {
                $result['navigation_conflicts'] = $navigationConflicts;
            }

            if ($unmappedColumns !== []) {
                $result['unmapped_columns'] = $unmappedColumns;
            }

            if ($unmappedLocales !== []) {
                $result['unmapped_locales'] = $unmappedLocales;
            }

            if ($preview->isEmpty($counts)) {
                $result['nothing_to_import'] = true;
            }

            if ($refusedRoles !== []) {
                $result['refused_roles'] = $refusedRoles;
            }

            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $this->info((string) __('capell-voyager-importer::commands.preview'));
            if ($urlConflicts !== []) {
                $this->warn((string) __('capell-voyager-importer::commands.url_conflicts_preview', ['conflicts' => VoyagerUrlConflicts::describe($urlConflicts)]));
            }

            if ($navigationConflicts !== []) {
                $this->warn((string) __('capell-voyager-importer::commands.navigation_conflicts_preview', ['conflicts' => implode(', ', array_map(static fn (array $conflict): string => $conflict['key'], $navigationConflicts))]));
            }

            if ($unmappedLocales !== []) {
                $this->warn((string) __('capell-voyager-importer::commands.unmapped_locales_preview', ['locales' => implode(', ', array_map(static fn (array $issue): string => $issue['language'] === null ? $issue['locale'] : $issue['locale'] . '=' . $issue['language'], $unmappedLocales))]));
            }

            if ($unmappedColumns !== []) {
                $this->warn((string) __('capell-voyager-importer::commands.unmapped_columns_preview', ['columns' => implode(', ', $unmappedColumns)]));
            }

            if ($preview->isEmpty($counts)) {
                $this->warn((string) __('capell-voyager-importer::commands.nothing_to_import'));
            }

            foreach (resolve(ResolveVoyagerPackageSkipsAction::class)->warnings($packageSkips) as $warning) {
                $this->warn($warning);
            }

            if ($missingPrerequisites !== []) {
                $this->warn((string) __('capell-voyager-importer::commands.missing_prerequisites_preview', ['missing' => implode(', ', $missingPrerequisites)]));
            }

            if ($refusedRoles !== []) {
                $this->warn((string) __('capell-voyager-importer::commands.refused_roles', ['roles' => implode(', ', $refusedRoles)]));
            }

            $this->table([(string) __('capell-voyager-importer::commands.entity'), (string) __('capell-voyager-importer::commands.count')], array_map(null, array_keys($counts), array_values($counts)));
        }

        return self::SUCCESS;
    }

    /**
     * What came over and what did not, so that a run without --json does not hide a page that was left alone.
     *
     * @param  array<array-key, mixed>  $summary
     */
    private function showResult(array $summary): void
    {
        $rows = [];
        foreach (is_array($summary['entities'] ?? null) ? $summary['entities'] : [] as $entity => $counts) {
            $row = [(string) $entity];
            foreach (['created', 'updated', 'skipped', 'conflict'] as $outcome) {
                $count = is_array($counts) ? ($counts[$outcome] ?? 0) : 0;
                $row[] = is_int($count) ? (string) $count : '0';
            }

            $rows[] = $row;
        }

        $this->table([
            (string) __('capell-voyager-importer::commands.entity'),
            (string) __('capell-voyager-importer::commands.result_created'),
            (string) __('capell-voyager-importer::commands.result_updated'),
            (string) __('capell-voyager-importer::commands.result_skipped'),
            (string) __('capell-voyager-importer::commands.result_conflict'),
        ], $rows);

        $left = array_values(array_filter(is_array($summary['unmapped_fields'] ?? null) ? $summary['unmapped_fields'] : [], is_string(...)));
        if ($left === []) {
            return;
        }

        $named = array_slice($left, 0, 20);
        $this->warn((string) __('capell-voyager-importer::commands.left_behind', ['count' => count($left), 'fields' => implode(', ', $named)]));
        if (count($left) > count($named)) {
            $this->warn((string) __('capell-voyager-importer::commands.left_behind_more', ['count' => count($left) - count($named)]));
        }
    }

    /** @param list<string> $only */
    private function handleInPlace(array $only, ?string $sourceHost): int
    {
        if ((bool) $this->option('dedicated')) {
            return $this->launchDedicated();
        }

        try {
            $session = $this->option('session');
            $process = (bool) $this->option('in-place-process');
            if (! $process && (($only !== ['settings'] && ($only !== [] || ! is_string($session))) || ($session !== null && (! is_string($session) || $session === '' || ! $this->option('execute'))))) {
                throw new ImportRefusedException('In-place execution currently supports only settings. Users, contributors and other entities are not implemented.');
            }

            foreach (['site-id', 'locale-map', 'role-map', 'post-url-prefix', 'publish-from-source-status', 'skip-unmapped', 'url-conflict', 'page-layout', 'page-blueprint', 'article-layout', 'article-blueprint', 'source-url', 'repoint-source', 'new-source'] as $name) {
                if ((! $process || in_array($name, ['role-map', 'repoint-source', 'new-source'], true)) && $this->option($name) !== null && $this->option($name) !== false) {
                    throw new ImportRefusedException('This option is not supported for in-place settings.');
                }
            }

            if ($this->option('execute') && ! $this->option('force')) {
                $this->error((string) __('capell-voyager-importer::commands.production_force_required'));

                return self::FAILURE;
            }

            $logical = $this->option('connection');
            $label = $this->option('source-label');
            $digest = $this->option('write-plan-digest');
            $actor = $this->option('actor-id');
            if (! is_string($label) || ($digest !== null && (! is_string($digest) || preg_match('/\A[a-f0-9]{64}\z/D', $digest) !== 1))) {
                throw new ImportRefusedException('A valid source label and preview digest are required.');
            }

            if ($process) {
                if ($logical !== null && ! in_array($logical, [config('voyager-importer.in_place.reader_connection'), config('voyager-importer.in_place.writer_connection'), config('voyager-importer.in_place.inspector_connection')], true)) {
                    throw InPlaceDatabaseRefusalReason::ProfileMismatch->exception('The requested source is outside the dedicated process profiles.');
                }

                $localeMap = [];
                $localeOption = $this->option('locale-map');
                if (is_string($localeOption) && $localeOption !== '') {
                    foreach (explode(',', $localeOption) as $mapping) {
                        $pair = explode('=', $mapping, 2);
                        if (count($pair) !== 2 || isset($localeMap[$pair[0]])) {
                            throw InPlaceDatabaseRefusalReason::Invalid->exception('Invalid locale map.');
                        }

                        $localeMap[$pair[0]] = $pair[1];
                    }
                }

                if (is_string($session) && $only === []) {
                    $saved = ImportSession::query()->where('uuid', $session)->firstOrFail();
                    $options = VoyagerImportOptions::fromArray($saved->resolution_map);
                } else {
                    $siteId = $this->option('site-id');
                    $options = VoyagerImportOptions::fromArray(['only' => $only, 'site_id' => is_string($siteId) ? (int) $siteId : null, 'locale_map' => $localeMap, 'post_url_prefix' => $this->option('post-url-prefix'), 'publish_from_source_status' => (bool) $this->option('publish-from-source-status'), 'skip_unmapped' => (bool) $this->option('skip-unmapped'), 'url_conflict' => $this->option('url-conflict') ?? 'fail', 'page_layout' => $this->option('page-layout'), 'page_blueprint' => $this->option('page-blueprint'), 'article_layout' => $this->option('article-layout'), 'article_blueprint' => $this->option('article-blueprint'), 'source_host' => $sourceHost]);
                }

                $result = resolve(RunDedicatedVoyagerImportAction::class)->handle($label, is_string($actor) ? (int) $actor : null, $options, (bool) $this->option('execute'), is_string($digest) ? $digest : null, is_string($session) ? $session : null);
            } else {
                $result = resolve(RunInPlaceVoyagerSettingsAction::class)->handle(is_string($logical) && $logical !== '' ? $logical : DB::getDefaultConnection(), $label, is_string($actor) ? (int) $actor : null, (bool) $this->option('execute'), is_string($digest) ? $digest : null, is_string($session) ? $session : null);
            }

            if (! $this->option('json')) {
                $this->warn((string) __('capell-voyager-importer::commands.in_place_scope'));
            }

            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $throwable) {
            if ($this->option('json')) {
                $reason = $throwable instanceof ImportRefusedException ? InPlaceDatabaseRefusalReason::tryFrom($throwable->getCode()) : null;
                $this->line(json_encode(['refused' => true, 'reason' => $reason?->key() ?? 'in_place_failed', 'cause' => SafeFailureCause::describe($throwable)], JSON_THROW_ON_ERROR));
            } else {
                $this->error((string) __('capell-voyager-importer::commands.execution_failed'));
                $this->error((string) __('capell-voyager-importer::commands.execution_cause', ['cause' => SafeFailureCause::describe($throwable)]));
            }

            return self::FAILURE;
        }
    }

    /**
     * Re-runs this command with --in-place-process in a child booted only with the restricted profiles; the child
     * validates every option again, so this process forwards them unchanged and never touches the import tables.
     */
    private function launchDedicated(): int
    {
        try {
            if ((bool) $this->option('in-place-process')) {
                throw InPlaceDatabaseRefusalReason::ProfileMismatch->exception('The dedicated launcher starts the restricted process itself.');
            }

            $names = [config('voyager-importer.in_place.inspector_connection'), config('voyager-importer.in_place.reader_connection'), config('voyager-importer.in_place.writer_connection')];
            if (array_filter($names, static fn (mixed $name): bool => is_string($name) && $name !== '') !== $names) {
                throw InPlaceDatabaseRefusalReason::ProfileMismatch->exception('Configure the in-place inspector, reader and writer connections before launching a dedicated import.');
            }

            $arguments = ['voyager-importer:import', '--in-place', '--in-place-process', '--no-interaction'];
            foreach (self::FORWARDED_VALUES as $name) {
                $value = $this->option($name);
                if (is_string($value)) {
                    $arguments[] = '--' . $name . '=' . $value;
                }
            }

            foreach (self::FORWARDED_FLAGS as $name) {
                if ((bool) $this->option($name)) {
                    $arguments[] = '--' . $name;
                }
            }

            [$inspector, $reader, $writer] = $names;

            return resolve(RunDedicatedImportProcessAction::class)->handle($inspector, $reader, $writer, $arguments, function (string $type, string $buffer): void {
                $type === Process::ERR ? $this->getOutput()->getErrorStyle()->write($buffer) : $this->getOutput()->write($buffer);
            });
        } catch (ImportRefusedException $exception) {
            if ($this->option('json')) {
                $this->line(json_encode(['refused' => true, 'reason' => InPlaceDatabaseRefusalReason::tryFrom($exception->getCode())?->key() ?? 'in_place_failed', 'cause' => SafeFailureCause::describe($exception)], JSON_THROW_ON_ERROR));
            } else {
                $this->error((string) __('capell-voyager-importer::commands.execution_failed'));
                $this->error((string) __('capell-voyager-importer::commands.execution_cause', ['cause' => SafeFailureCause::describe($exception)]));
            }

            return self::FAILURE;
        }
    }
}
