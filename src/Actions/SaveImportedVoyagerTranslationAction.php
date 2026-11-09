<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Actions\ContentGraph\RebuildContentGraphForModelAction;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Models\Translation;
use Capell\Core\Support\CapellCoreHelper;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Support\DatabaseImportWriteGuard;
use Illuminate\Database\Eloquent\Model;

final class SaveImportedVoyagerTranslationAction
{
    /** @param array<string, mixed> $attributes */
    public function handle(Translation $translation, array $attributes, Model $target, ?int $actorId): Translation
    {
        $targetKey = $target->getKey();
        if (! is_int($targetKey) && ! is_string($targetKey)) {
            throw new ImportRefusedException('Imported translation target requires a scalar key.');
        }
        // Core's translation-saved listener creates URLs outside the source-key journal.
        if ($actorId !== null) {
            $attributes['updated_by'] = $actorId;
            if (! $translation->exists) {
                $attributes['created_by'] = $actorId;
            }
        }
        $translation->forceFill($attributes)->saveQuietly();
        CapellCoreHelper::flushCache([
            CacheEnum::SiteLanguages->value,
            CacheEnum::FirstPageByTypeForSite->value,
            CacheEnum::RelationExists->value,
        ]);
        $finalise = static function () use ($target): void {
            $fresh = $target->newQuery()->find($target->getKey());
            if ($fresh instanceof Model) {
                RebuildContentGraphForModelAction::run($fresh);
            }
        };
        $key = 'content-graph:' . $target::class . ':' . $targetKey;
        if (! DatabaseImportWriteGuard::deferWithin($key, $finalise)) {
            defer($finalise, $key, always: true);
        }

        return $translation;
    }
}
