<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\PageUrl;
use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\PublicRecords;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Illuminate\Support\Facades\DB;

final class DeactivateImportedVoyagerUrlAction
{
    public function handle(ImportSession $session, string $key, string $entity, int $siteId): ?DatabaseRollbackChange
    {
        $mapping = DB::table(TableName::resolve('import_source_keys'))->where('site_scope', 'site:' . $siteId)
            ->where('source_environment', $session->source_environment)->where('entity_type', $entity)
            ->where('source_key_hash', hash('sha256', $key))->first();
        if ($mapping === null) {
            return null;
        }

        if ($mapping->target_class !== PageUrl::class) {
            throw new ImportRefusedException('The imported URL target is invalid.');
        }

        $targetId = $mapping->target_id;
        if (! is_int($targetId) && ! is_string($targetId)) {
            throw new ImportRefusedException('The imported URL target identity is invalid.');
        }

        $url = PageUrl::query()->withoutGlobalScopes()->whereKey($targetId)->firstOrFail();
        $data = ['url' => $url->url, 'site_id' => $url->site_id, 'language_id' => $url->language_id,
            'pageable_type' => $url->pageable_type, 'pageable_id' => $url->pageable_id, 'status' => false];
        if (PublicRecords::mustRefuse($url, PageUrl::class, $data)) {
            // The page stays on the site until somebody takes it down, and so does its address.
            return null;
        }

        $result = resolve(SourceKeyImporter::class)->import(
            $session,
            $entity,
            $key,
            $data,
            PageUrl::class,
            static function (PageUrl $target): PageUrl {
                $target->forceFill(['status' => false])->save();

                return $target;
            },
        );
        if ($result->outcome === 'conflict') {
            throw new ImportRefusedException('A destination URL has changed.');
        }

        return in_array($result->outcome, ['created', 'updated'], true)
            ? new DatabaseRollbackChange($url->refresh(), $result->beforeImage, $result) : null;
    }
}
