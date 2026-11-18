<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Support\Permissions\SiteAccess;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\VoyagerImporter\Data\VoyagerPlannedRecord;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps a declarative run inside the one site it was started for: every site-owned
 * record and every source reference must name the run's site, the actor must be able
 * to manage that site, and records or references shared across sites need an actor
 * with access to every site.
 */
final class AuthoriseVoyagerPlannedRecordsAction
{
    /** @param list<VoyagerPlannedRecord> $records */
    public function handle(array $records, int $siteId, int $actorId): void
    {
        $shared = false;
        $runScope = 'site:' . $siteId;
        foreach ($records as $record) {
            if ($record->siteId === null) {
                $shared = true;
            } elseif ($record->siteId !== $siteId) {
                throw new ImportRefusedException('A planned record belongs to a different site than this import run.');
            }

            foreach ($record->references as $reference) {
                if ($reference['scope'] === 'global') {
                    $shared = true;
                } elseif ($reference['scope'] !== $runScope) {
                    throw new ImportRefusedException('A planned record refers to a record imported for another site.');
                }
            }
        }

        $access = SiteAccess::forActor($this->actor($actorId), acrossAssignedSites: true);
        if (! $access->canSiteId($siteId)) {
            throw new ImportRefusedException('The import actor cannot manage the site this run writes to.');
        }

        if ($shared && ! $access->isGlobal()) {
            throw new ImportRefusedException('Only an actor with access to every site can import records shared across sites.');
        }
    }

    private function actor(int $actorId): ?Authenticatable
    {
        $class = config('auth.providers.users.model');
        if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        $actor = $class::query()->find($actorId);

        return $actor instanceof Authenticatable ? $actor : null;
    }
}
