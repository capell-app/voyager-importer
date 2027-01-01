<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\PublicRecords;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\VoyagerImporter\Bridges\VoyagerBlogBridge;
use Capell\VoyagerImporter\Data\VoyagerImportCounts;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Capell\VoyagerImporter\Data\VoyagerPageImportResult;
use Capell\VoyagerImporter\Support\VoyagerPublicationDate;
use Capell\VoyagerImporter\Support\VoyagerSourceRowException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class ImportVoyagerPostsAction
{
    /** Source columns the importer writes itself; any other non-empty column needs a contributor mapping or --skip-unmapped. */
    public const array MAPPED_COLUMNS = ['id', 'title', 'body', 'status', 'slug', 'author_id', 'deleted_at', 'created_at', 'updated_at', 'seo_title', 'meta_description', 'excerpt'];

    /** What a post says about itself in search results and lists. Capell keeps it with the words of the post. */
    private const array WORDS_AROUND = ['title' => 'seo_title', 'description' => 'meta_description', 'summary' => 'excerpt'];

    /** Voyager writes 0 into every post that is not a featured one, which is not content. */
    public static function isUnset(string $field, mixed $value): bool
    {
        return $value === null || $value === '' || ($field === 'featured' && in_array($value, [0, '0', false], true));
    }

    public function handle(ImportSession $session, DatabaseSourceManifest $source, VoyagerImportOptions $options): VoyagerPageImportResult
    {
        $counts = new VoyagerImportCounts;
        $changes = [];
        $skippedFields = [];
        if (! in_array('posts', $source->tables, true)) {
            return new VoyagerPageImportResult($counts->toArray(), $changes, $skippedFields);
        }

        $article = VoyagerBlogBridge::newArticle();
        if (! $article instanceof Model) {
            return new VoyagerPageImportResult($counts->toArray(), $changes, $skippedFields);
        }

        if ($options->siteId === null || $session->target_type !== 'site' || $session->target_id !== $options->siteId) {
            throw new ImportRefusedException((string) __('capell-voyager-importer::commands.target_site_posts'));
        }

        $site = Site::query()->findOrFail($options->siteId);
        $targets = resolve(ResolveVoyagerLayoutTargetsAction::class)->handle($site, $options, true);
        $layout = $targets['layout'];
        $blueprint = $targets['blueprint'];
        if (! $layout instanceof Layout || ! $blueprint instanceof Blueprint) {
            throw new ImportRefusedException((string) __('capell-voyager-importer::commands.missing_prerequisites', ['missing' => implode(', ', resolve(ResolveVoyagerLayoutTargetsAction::class)->missing($site, $options, ['posts'], true))]));
        }

        $authors = resolve(ResolveVoyagerAuthorAction::class);
        foreach (DB::connection($source->connection)->table('posts')->orderBy('id')->cursor() as $item) {
            $row = (array) $item;
            $id = $row['id'] ?? null;
            try {
                $title = $row['title'] ?? null;
                $body = $row['body'] ?? null;
                $status = $row['status'] ?? null;
                if ((! is_string($id) && ! is_int($id)) || ! is_string($title) || ($body !== null && ! is_string($body)) || ! is_string($status)) {
                    throw new ImportRefusedException('A source post is missing required fields.');
                }

                if (is_string($body) && str_contains($body, '/storage/')) {
                    $unmapped = 0;
                    $body = resolve(RewriteImportedVoyagerHtmlAction::class)->handle($body, $session, $source, $options, $unmapped);
                    if ($unmapped > 0) {
                        $skippedFields[] = 'posts:' . $id . ':body: ' . $unmapped . ' unresolved media URL(s)';
                    }
                }

                $status = strtoupper(trim($status));
                if (! in_array($status, ['ACTIVE', 'INACTIVE', 'PUBLISHED', 'PUBLISH', 'DRAFT', 'PENDING'], true)) {
                    throw new ImportRefusedException('A source post has an unsupported status.');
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
                $custom = $columnMapper->handle('posts', $row, clone $article);
                foreach ($custom as $field => $value) {
                    if (is_string($value)) {
                        $unmapped = 0;
                        $nonMedia = 0;
                        $custom[$field] = resolve(RewriteImportedVoyagerJsonAction::class)->handle($value, $session, $source, $options, $unmapped, $nonMedia);
                        if ($unmapped > 0) {
                            $skippedFields[] = 'posts:' . $id . ':' . $field . ': ' . $unmapped . ' unresolved media URL(s)';
                        }

                        if ($nonMedia > 0) {
                            $skippedFields[] = 'posts:' . $id . ':' . $field . ': ' . $nonMedia . ' non-media values skipped';
                        }
                    }
                }

                $author = $authors->handle('posts', $id, $row['author_id'] ?? null, clone $article, $session, $source);
                if ($author['report'] !== null) {
                    $skippedFields[] = $author['report'];
                }

                $customSources = $columnMapper->sourceColumns('posts');
                foreach ($row as $field => $fieldValue) {
                    if (! in_array($field, self::MAPPED_COLUMNS, true) && ! in_array($field, $customSources, true) && ($field !== 'template' || ! $templateMapped) && ! self::isUnset($field, $fieldValue)) {
                        if (! $options->skipUnmapped) {
                            throw new ImportRefusedException('A source post has content that cannot yet be imported safely.');
                        }

                        $skippedFields[] = 'posts:' . $id . ':' . $field;
                    }
                }

                $slug = $row['slug'] ?? null;
                if ($slug !== null && (! is_string($slug) || preg_match('~\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z~D', $slug) !== 1)) {
                    throw new ImportRefusedException('A source post has an invalid slug.');
                }

                if (is_string($slug) && $options->postUrlPrefix === null) {
                    throw new ImportRefusedException('A source post URL prefix is required.');
                }

                $deleted = $row['deleted_at'] ?? null;
                if ($deleted !== null && ! is_string($deleted)) {
                    throw new ImportRefusedException('A source post has an invalid deletion date.');
                }

                $data = ['title' => $title, 'body' => $body, 'status' => $status, 'deleted_at' => $deleted, 'publish' => $options->publishFromSourceStatus, 'site_id' => $site->id, 'language_id' => $site->language_id, 'layout_id' => $pageLayout->id, 'blueprint_id' => $blueprint->id, 'contributed' => $custom, ...$author['attributes']];
                $key = $source->sourceKey((string) $id);
                // Not part of the compared data: a page that came over before this date was kept stays as it is.
                $createdAt = $row['created_at'] ?? null;
                if ($deleted !== null && resolve(HasImportedVoyagerPageBeenEditedAction::class)->handle($session, 'post', $key, $site->id, $article::class)) {
                    $counts->record('conflict');
                    $skippedFields[] = 'posts:' . $id . ':kept (deleted on the old site, changed in Capell)';

                    continue;
                }

                if ($deleted !== null) {
                    $urlChange = resolve(DeactivateImportedVoyagerUrlAction::class)->handle($session, $key, 'post-url', $site->id);
                    if ($urlChange !== null) {
                        $changes[] = $urlChange;
                    }
                }

                $result = resolve(SourceKeyImporter::class)->import(
                    $session,
                    'post',
                    $key,
                    $data,
                    $article::class,
                    static function (Model $page) use ($title, $site, $pageLayout, $blueprint, $options, $status, $deleted, $custom, $author, $createdAt): Model {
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

                        // A new post without an author is signed by whoever makes it. This one was only brought here.
                        if ($page->wasRecentlyCreated && $author['attributes'] === [] && $page->getAttribute('author_id') !== null) {
                            $page->forceFill(['author_id' => null])->saveQuietly();
                        }

                        return $page;
                    },
                );
                $counts->record($result->outcome);
                if ($result->outcome === 'conflict') {
                    continue;
                }

                $page = VoyagerBlogBridge::findArticle($result->targetId) ?? throw new ImportRefusedException('A destination post is unavailable.');
                if (PublicRecords::mustStayAsTheyAre($page)) {
                    // The row of the page did not change. Its words or its address may have.
                    continue;
                }

                if (in_array($result->outcome, ['created', 'updated'], true)) {
                    $changes[] = new DatabaseRollbackChange($page, $result->beforeImage, $result);
                }

                $meta = [...($slug !== null ? ['slug' => $slug] : []), ...self::wordsAround($row)];
                $translationData = ['title' => $title, 'content' => $body, 'language_id' => $site->language_id, 'translatable_type' => $page->getMorphClass(), 'translatable_id' => $page->id, ...($meta !== [] ? ['meta' => $meta] : [])];
                $translationResult = resolve(SourceKeyImporter::class)->import(
                    $session,
                    'post-translation',
                    $key,
                    $translationData,
                    Translation::class,
                    static fn (Translation $translation): Translation => resolve(SaveImportedVoyagerTranslationAction::class)->handle($translation, $translationData, $page, $session->user_id),
                );
                if ($translationResult->outcome === 'conflict') {
                    // Somebody has worked on these words here. They stay, and the rest of the import goes on.
                    $skippedFields[] = 'posts:' . $id . ':text kept (changed in Capell)';

                    continue;
                }

                if (in_array($translationResult->outcome, ['created', 'updated'], true)) {
                    $translation = Translation::query()->withoutGlobalScopes()->findOrFail($translationResult->targetId);
                    $changes[] = new DatabaseRollbackChange($translation, $translationResult->beforeImage, $translationResult);
                }

                if (is_string($slug) && $deleted === null && $options->urlConflict === 'skip' && resolve(ImportVoyagerPageUrlAction::class)->conflicts($session, 'post-url', $key, $site->id, $site->language_id, rtrim($options->postUrlPrefix ?? '', '/') . '/' . $slug)) {
                    $skippedFields[] = 'posts:' . $id . ':url ' . rtrim($options->postUrlPrefix ?? '', '/') . '/' . $slug . ' skipped (destination URL exists)';
                } elseif (is_string($slug) && $deleted === null) {
                    $urlData = ['url' => rtrim($options->postUrlPrefix ?? '', '/') . '/' . $slug, 'site_id' => $site->id, 'language_id' => $site->language_id, 'pageable_type' => $page->getMorphClass(), 'pageable_id' => $page->id, 'status' => true];
                    $urlResult = resolve(SourceKeyImporter::class)->import(
                        $session,
                        'post-url',
                        $key,
                        $urlData,
                        PageUrl::class,
                        static function (PageUrl $url) use ($urlData): PageUrl {
                            if (ImportVoyagerPageUrlAction::urlTaken($urlData['site_id'], $urlData['language_id'], $urlData['url'], $url->exists ? $url->getKey() : null)) {
                                throw new ImportRefusedException('A destination post URL already exists.');
                            }

                            $url->forceFill([...$urlData, 'is_manual' => false])->save();

                            return $url;
                        },
                    );
                    if ($urlResult->outcome === 'conflict') {
                        throw new ImportRefusedException('A destination post URL has changed.');
                    }

                    if (in_array($urlResult->outcome, ['created', 'updated'], true)) {
                        $url = PageUrl::query()->withoutGlobalScopes()->findOrFail($urlResult->targetId);
                        $changes[] = new DatabaseRollbackChange($url, $urlResult->beforeImage, $urlResult);
                    }
                }
            } catch (Throwable $exception) {
                throw VoyagerSourceRowException::wrap('posts', $id, $exception);
            }
        }

        return new VoyagerPageImportResult($counts->toArray(), $changes, $skippedFields);
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<string, string>
     */
    private static function wordsAround(array $row): array
    {
        $words = array_map(static fn (string $column): mixed => $row[$column] ?? null, self::WORDS_AROUND);

        return array_filter($words, static fn (mixed $value): bool => is_string($value) && trim($value) !== '');
    }
}
