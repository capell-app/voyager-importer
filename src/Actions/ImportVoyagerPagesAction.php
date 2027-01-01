<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\PublicRecords;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\VoyagerImporter\Data\VoyagerImportCounts;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Capell\VoyagerImporter\Data\VoyagerPageImportResult;
use Capell\VoyagerImporter\Support\VoyagerPublicationDate;
use Capell\VoyagerImporter\Support\VoyagerSourceRowException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class ImportVoyagerPagesAction
{
    /** Source columns the importer writes itself; any other non-empty column needs a contributor mapping or --skip-unmapped. */
    public const array MAPPED_COLUMNS = ['id', 'title', 'body', 'status', 'slug', 'meta_title', 'meta_description', 'excerpt', 'author_id', 'deleted_at', 'created_at', 'updated_at'];

    public function handle(ImportSession $session, DatabaseSourceManifest $source, VoyagerImportOptions $options): VoyagerPageImportResult
    {
        $counts = new VoyagerImportCounts;
        $changes = [];
        $skippedFields = [];
        if (! in_array('pages', $source->tables, true)) {
            return new VoyagerPageImportResult($counts->toArray(), $changes, $skippedFields);
        }

        if ($options->siteId === null || $session->target_type !== 'site' || $session->target_id !== $options->siteId) {
            throw new ImportRefusedException((string) __('capell-voyager-importer::commands.target_site_pages'));
        }

        $site = Site::query()->findOrFail($options->siteId);
        $targets = resolve(ResolveVoyagerLayoutTargetsAction::class)->handle($site, $options, false);
        $layout = $targets['layout'];
        $blueprint = $targets['blueprint'];
        if (! $layout instanceof Layout || ! $blueprint instanceof Blueprint) {
            throw new ImportRefusedException((string) __('capell-voyager-importer::commands.missing_prerequisites', ['missing' => implode(', ', resolve(ResolveVoyagerLayoutTargetsAction::class)->missing($site, $options, ['pages'], false))]));
        }

        $authors = resolve(ResolveVoyagerAuthorAction::class);
        foreach (DB::connection($source->connection)->table('pages')->orderBy('id')->cursor() as $item) {
            $row = (array) $item;
            $id = $row['id'] ?? null;
            try {
                $title = $row['title'] ?? null;
                $body = $row['body'] ?? null;
                $status = $row['status'] ?? null;
                if ((! is_string($id) && ! is_int($id)) || ! is_string($title) || ($body !== null && ! is_string($body)) || ! is_string($status)) {
                    throw new ImportRefusedException('A source page is missing required fields.');
                }

                if (is_string($body) && str_contains($body, '/storage/')) {
                    $unmapped = 0;
                    $body = resolve(RewriteImportedVoyagerHtmlAction::class)->handle($body, $session, $source, $options, $unmapped);
                    if ($unmapped > 0) {
                        $skippedFields[] = 'pages:' . $id . ':body: ' . $unmapped . ' unresolved media URL(s)';
                    }
                }

                $status = strtoupper(trim($status));
                if (! in_array($status, ['ACTIVE', 'INACTIVE', 'PUBLISHED', 'PUBLISH', 'DRAFT', 'PENDING'], true)) {
                    throw new ImportRefusedException('A source page has an unsupported status.');
                }

                $pageLayout = $layout;
                $templateMapped = false;
                $template = $row['template'] ?? null;
                if ($template !== null && $template !== '') {
                    if (! is_string($template)) {
                        throw new ImportRefusedException('A source template has an invalid value.');
                    }

                    $mappedLayout = resolve(ResolveVoyagerTemplateAction::class)->handle($template, $site->id);
                    if ($mappedLayout instanceof Layout) {
                        $pageLayout = $mappedLayout;
                        $templateMapped = true;
                    }
                }

                $columnMapper = resolve(MapVoyagerColumnsAction::class);
                $custom = $columnMapper->handle('pages', $row, new Page);
                foreach ($custom as $field => $value) {
                    if (is_string($value)) {
                        $unmapped = 0;
                        $nonMedia = 0;
                        $custom[$field] = resolve(RewriteImportedVoyagerJsonAction::class)->handle($value, $session, $source, $options, $unmapped, $nonMedia);
                        if ($unmapped > 0) {
                            $skippedFields[] = 'pages:' . $id . ':' . $field . ': ' . $unmapped . ' unresolved media URL(s)';
                        }

                        if ($nonMedia > 0) {
                            $skippedFields[] = 'pages:' . $id . ':' . $field . ': ' . $nonMedia . ' non-media values skipped';
                        }
                    }
                }

                $author = $authors->handle('pages', $id, $row['author_id'] ?? null, new Page, $session, $source);
                if ($author['report'] !== null) {
                    $skippedFields[] = $author['report'];
                }

                $description = $row['meta_description'] ?? null;
                if ($description !== null && ! is_string($description)) {
                    throw new ImportRefusedException('A source page has an invalid meta description.');
                }

                $metaTitle = $row['meta_title'] ?? null;
                if ($metaTitle !== null && ! is_string($metaTitle)) {
                    throw new ImportRefusedException('A source page has an invalid meta title.');
                }

                $summary = is_string($row['excerpt'] ?? null) && trim($row['excerpt']) !== '' ? $row['excerpt'] : null;
                $customSources = $columnMapper->sourceColumns('pages');
                foreach ($row as $field => $fieldValue) {
                    if (! in_array($field, self::MAPPED_COLUMNS, true) && ! in_array($field, $customSources, true) && ($field !== 'template' || ! $templateMapped) && $fieldValue !== null && $fieldValue !== '') {
                        if (! $options->skipUnmapped) {
                            throw new ImportRefusedException('Source page column "' . $field . '" has content that cannot yet be imported; use --skip-unmapped to report it instead.');
                        }

                        $skippedFields[] = 'pages:' . $id . ':' . $field;
                    }
                }

                $slug = $row['slug'] ?? null;
                if ($slug !== null && (! is_string($slug) || ($slug !== '/' && preg_match('~\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z~D', $slug) !== 1))) {
                    throw new ImportRefusedException('A source page has an invalid slug.');
                }

                $deleted = $row['deleted_at'] ?? null;
                if ($deleted !== null && ! is_string($deleted)) {
                    throw new ImportRefusedException('A source page has an invalid deletion date.');
                }

                $data = ['title' => $title, 'body' => $body, 'status' => $status, 'deleted_at' => $deleted, 'publish' => $options->publishFromSourceStatus, 'site_id' => $site->id, 'language_id' => $site->language_id, 'layout_id' => $pageLayout->id, 'blueprint_id' => $blueprint->id, 'contributed' => $custom, ...$author['attributes']];
                $key = $source->sourceKey((string) $id);
                // Not part of the compared data: a page that came over before this date was kept stays as it is.
                $createdAt = $row['created_at'] ?? null;
                if ($deleted !== null && resolve(HasImportedVoyagerPageBeenEditedAction::class)->handle($session, 'page', $key, $site->id, Page::class)) {
                    $counts->record('conflict');
                    $skippedFields[] = 'pages:' . $id . ':kept (deleted on the old site, changed in Capell)';

                    continue;
                }

                if ($deleted !== null) {
                    $urlChange = resolve(DeactivateImportedVoyagerUrlAction::class)->handle($session, $key, 'page-url', $site->id);
                    if ($urlChange !== null) {
                        $changes[] = $urlChange;
                    }
                }

                $result = resolve(SourceKeyImporter::class)->import(
                    $session,
                    'page',
                    $key,
                    $data,
                    Page::class,
                    static function (Page $page) use ($title, $site, $pageLayout, $blueprint, $options, $status, $deleted, $custom, $author, $createdAt): Page {
                        $page->forceFill(['site_id' => $site->id, 'blueprint_id' => $blueprint->id]);
                        $page->forceFill([
                            ...$custom,
                            ...$author['attributes'],
                            'uuid' => $page->exists ? $page->uuid : (string) Str::uuid(),
                            'name' => $title, 'site_id' => $site->id,
                            'layout_id' => $pageLayout->id, 'blueprint_id' => $blueprint->id,
                            'visible_from' => $options->publishFromSourceStatus && in_array($status, ['ACTIVE', 'PUBLISHED', 'PUBLISH'], true) && ! PublicRecords::importerMayNotPublish($page)
                                ? ($page->exists && ! PublishSentinel::isDraftValue($page->visible_from) ? $page->visible_from : VoyagerPublicationDate::from($createdAt))
                                : PublishSentinel::draftValue(),
                            'deleted_at' => $deleted,
                        ])->save();

                        return $page;
                    },
                );
                $counts->record($result->outcome);
                if ($result->outcome === 'conflict') {
                    continue;
                }

                $page = Page::query()->withoutGlobalScopes()->findOrFail($result->targetId);
                if (PublicRecords::mustStayAsTheyAre($page)) {
                    // The row of the page did not change. Its words or its address may have.
                    continue;
                }

                if (in_array($result->outcome, ['created', 'updated'], true)) {
                    $changes[] = new DatabaseRollbackChange($page, $result->beforeImage, $result);
                }

                $translationData = ['title' => $title, 'content' => $body, 'language_id' => $site->language_id, 'translatable_type' => $page->getMorphClass(), 'translatable_id' => $page->id, 'meta' => ['description' => $description, ...($slug !== null ? ['slug' => $slug] : []), ...(array_key_exists('meta_title', $row) ? ['title' => $metaTitle] : []), ...($summary !== null ? ['summary' => $summary] : [])]];
                $translationResult = resolve(SourceKeyImporter::class)->import(
                    $session,
                    'page-translation',
                    $key,
                    $translationData,
                    Translation::class,
                    static fn (Translation $translation): Translation => resolve(SaveImportedVoyagerTranslationAction::class)->handle($translation, $translationData, $page, $session->user_id),
                );
                if ($translationResult->outcome === 'conflict') {
                    // Somebody has worked on these words here. They stay, and the rest of the import goes on.
                    $skippedFields[] = 'pages:' . $id . ':text kept (changed in Capell)';

                    continue;
                }

                if (in_array($translationResult->outcome, ['created', 'updated'], true)) {
                    $translation = Translation::query()->withoutGlobalScopes()->findOrFail($translationResult->targetId);
                    $changes[] = new DatabaseRollbackChange($translation, $translationResult->beforeImage, $translationResult);
                }

                if (is_string($slug) && $deleted === null) {
                    $url = ImportVoyagerPageUrlAction::urlForSlug($slug);
                    $urlAction = resolve(ImportVoyagerPageUrlAction::class);
                    if ($options->urlConflict === 'skip' && $urlAction->conflicts($session, 'page-url', $key, $site->id, $site->language_id, $url)) {
                        // The page is kept without claiming the URL, so the operator can route it in admin.
                        $skippedFields[] = 'pages:' . $id . ':url ' . $url . ' skipped (' . ($url === '/' ? 'home page: map manually' : 'destination URL exists') . ')';
                    } else {
                        $urlChange = $urlAction->handle($session, 'page-url', $key, $site->id, $site->language_id, $page, $url);
                        if ($urlChange instanceof DatabaseRollbackChange) {
                            $changes[] = $urlChange;
                        }
                    }
                }
            } catch (Throwable $exception) {
                throw VoyagerSourceRowException::wrap('pages', $id, $exception);
            }
        }

        return new VoyagerPageImportResult($counts->toArray(), $changes, $skippedFields);
    }
}
