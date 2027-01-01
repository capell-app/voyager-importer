<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\Translation;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Whether somebody worked here on a page or post that the old site has deleted since. Then it stays, with its address. */
final class HasImportedVoyagerPageBeenEditedAction
{
    /** @param  class-string<Model>  $class */
    public function handle(ImportSession $session, string $entity, string $key, int $siteId, string $class): bool
    {
        $id = DB::table(TableName::resolve('import_source_keys'))->where('site_scope', 'site:' . $siteId)
            ->where('source_environment', $session->source_environment)->where('entity_type', $entity)
            ->where('source_key_hash', hash('sha256', $key))->where('target_class', $class)->value('target_id');
        $page = $id === null ? null : $class::query()->withoutGlobalScopes()->find($id);

        // Already in the bin, or never here: nothing to keep.
        if (! $page instanceof Model || $page->getAttribute('deleted_at') !== null) {
            return false;
        }

        $importer = resolve(SourceKeyImporter::class);

        return ! $importer->isAsImported($page)
            || Translation::query()->withoutGlobalScopes()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->getKey())->get()
                ->contains(static fn (Translation $words): bool => ! $importer->isAsImported($words));
    }
}
