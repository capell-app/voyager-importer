<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\TableName;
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
use Capell\VoyagerImporter\Data\VoyagerTranslationGroup;
use Capell\VoyagerImporter\Support\VoyagerSourceRowException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ImportVoyagerTranslationsAction
{
    public function handle(ImportSession $session, DatabaseSourceManifest $source, VoyagerImportOptions $options): VoyagerPageImportResult
    {
        $counts = new VoyagerImportCounts;
        $changes = [];
        if (! in_array('translations', $source->tables, true)) {
            return new VoyagerPageImportResult($counts->toArray(), $changes);
        }

        if ($options->siteId === null || $session->target_type !== 'site' || $session->target_id !== $options->siteId) {
            throw new ImportRefusedException('A target site is required for translations.');
        }

        /** @var array<string, VoyagerTranslationGroup> $groups */
        $groups = [];
        $unsupported = [];
        $skippedFields = [];
        foreach (DB::connection($source->connection)->table('translations')->orderBy('id')->cursor() as $row) {
            $rowId = $row->id ?? null;
            try {
                $table = $row->table_name ?? null;
                $id = $row->foreign_key ?? null;
                $locale = $row->locale ?? null;
                $column = $row->column_name ?? null;
                $value = $row->value ?? null;
                if (is_string($table) && ! in_array($table, ['pages', 'posts'], true)) {
                    $label = in_array($table, ['menu_items', 'categories'], true) ? $table : 'other';
                    $unsupported[$label] = ($unsupported[$label] ?? 0) + 1;
                    $counts->record('skipped');

                    continue;
                }

                if (! is_string($table) || (! is_string($id) && ! is_int($id)) || ! is_string($locale) || ! is_string($column) || ! is_string($value)) {
                    throw new ImportRefusedException('A source translation has invalid fields.');
                }

                if ($value === '' && $column !== 'title' && $column !== 'body') {
                    // Voyager stores a row for every field of a translated record, filled in or not.
                    $counts->record('skipped');

                    continue;
                }

                if (! in_array($column, VoyagerTranslationGroup::COLUMNS, true)) {
                    if (! $options->skipUnmapped && ($table === 'pages' || CapellCore::isPackageEnabled('capell-app/blog'))) {
                        throw new ImportRefusedException('Source translation column "' . $column . '" has content that cannot yet be imported; use --skip-unmapped to report it instead.');
                    }

                    $counts->record('skipped');
                    $skippedFields[] = 'translations:' . $table . ':' . $id . ':' . $column;

                    continue;
                }

                $groupKey = json_encode([$table, (string) $id, $locale], JSON_THROW_ON_ERROR);
                $group = $groups[$groupKey] ?? new VoyagerTranslationGroup($table, (string) $id, $locale, sourceId: is_string($rowId) || is_int($rowId) ? (string) $rowId : null);
                $groups[$groupKey] = $group->add($column, $value);
            } catch (Throwable $exception) {
                throw VoyagerSourceRowException::wrap('translations', $rowId, $exception);
            }
        }

        foreach ($groups as $groupKey => $group) {
            try {
                if ($group->table === 'posts' && ! CapellCore::isPackageEnabled('capell-app/blog')) {
                    $counts->record('skipped', $group->count());

                    continue;
                }

                $languageCode = $options->localeMap[$group->locale] ?? null;
                if (! is_string($languageCode)) {
                    throw new ImportRefusedException('A source locale has no language mapping.');
                }

                $language = Language::query()->where('code', $languageCode)->firstOrFail();
                $entity = $group->table === 'pages' ? 'page' : 'post';
                $targetClass = $group->table === 'pages' ? Page::class : $this->postModel();
                $sourceKey = $source->sourceKey((string) $group->foreignKey);
                $mapping = DB::table(TableName::resolve('import_source_keys'))->where('site_scope', 'site:' . $options->siteId)
                    ->where('source_environment', $session->source_environment)->where('entity_type', $entity)
                    ->where('source_key_hash', hash('sha256', $sourceKey))->first();
                if ($mapping === null || $targetClass === null || $mapping->target_class !== $targetClass || ! class_exists($targetClass)) {
                    throw new ImportRefusedException('The translated source content is not imported.');
                }

                $target = $targetClass::query()->withoutGlobalScopes()->find($mapping->target_id);
                $targetSite = $target instanceof Model ? $target->getAttribute('site_id') : null;
                if (! $target instanceof Model || (! is_int($targetSite) && ! is_string($targetSite)) || (string) $targetSite !== (string) $options->siteId) {
                    throw new ImportRefusedException('The translated target is unavailable.');
                }

                if (PublicRecords::mustStayAsTheyAre($target)) {
                    $counts->record('conflict', $group->count());

                    continue;
                }

                $unmapped = 0;
                $body = $group->body === null ? null : resolve(RewriteImportedVoyagerHtmlAction::class)->handle($group->body, $session, $source, $options, $unmapped);
                if ($unmapped > 0) {
                    $skippedFields[] = 'translations:' . $group->table . ':' . $group->foreignKey . ':body: ' . $unmapped . ' unresolved media URL(s)';
                }

                $attributes = ['title' => $group->title, 'content' => $body, 'language_id' => $language->id,
                    'translatable_type' => $target->getMorphClass(), 'translatable_id' => $target->getKey(), ...($group->slug !== null ? ['meta' => ['slug' => $group->slug]] : [])];
                $key = $source->sourceKey((string) $groupKey);
                $result = resolve(SourceKeyImporter::class)->import(
                    $session,
                    'translation',
                    $key,
                    $attributes,
                    Translation::class,
                    static function (Translation $translation) use ($attributes, $target, $session): Translation {
                        if (! $translation->exists && Translation::query()->where('language_id', $attributes['language_id'])
                            ->where('translatable_type', $attributes['translatable_type'])->where('translatable_id', $attributes['translatable_id'])->exists()) {
                            throw new ImportRefusedException('The destination translation already exists.');
                        }

                        return resolve(SaveImportedVoyagerTranslationAction::class)->handle($translation, $attributes, $target, $session->user_id);
                    },
                );
                $counts->record($result->outcome, $group->count());
                if ($result->outcome === 'conflict') {
                    // The address of a text that was changed here may have changed with it, so both stay.
                    $skippedFields[] = 'translations:' . $group->table . ':' . $group->foreignKey . ':text kept (changed in Capell)';

                    continue;
                }

                if (in_array($result->outcome, ['created', 'updated'], true)) {
                    $translation = Translation::query()->withoutGlobalScopes()->findOrFail($result->targetId);
                    $changes[] = new DatabaseRollbackChange($translation, $result->beforeImage, $result);
                }

                // Saving quietly skips core's URL listener, so the translated slug is routed here and journalled.
                if ($group->slug !== null && $target->getAttribute('deleted_at') === null) {
                    $url = ($group->table === 'posts' ? rtrim($options->postUrlPrefix ?? '', '/') : '') . '/' . $group->slug;
                    $urlAction = resolve(ImportVoyagerPageUrlAction::class);
                    if ($options->urlConflict === 'skip' && $urlAction->conflicts($session, 'translation-url', $key, $options->siteId, $language->id, $url)) {
                        $skippedFields[] = 'translations:' . $group->table . ':' . $group->foreignKey . ':url ' . $url . ' skipped (destination URL exists)';
                    } else {
                        $urlChange = $urlAction->handle($session, 'translation-url', $key, $options->siteId, $language->id, $target, $url);
                        if ($urlChange instanceof DatabaseRollbackChange) {
                            $changes[] = $urlChange;
                        }
                    }
                }
            } catch (Throwable $exception) {
                throw VoyagerSourceRowException::wrap('translations', $group->sourceId, $exception);
            }
        }

        foreach ($unsupported as $table => $count) {
            $skippedFields[] = "translations.{$table}: {$count} skipped";
        }

        return new VoyagerPageImportResult($counts->toArray(), $changes, $skippedFields);
    }

    /** @return class-string<Model>|null */
    private function postModel(): ?string
    {
        return VoyagerBlogBridge::articleClass();
    }
}
