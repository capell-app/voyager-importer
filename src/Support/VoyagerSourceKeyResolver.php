<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Models\ImportSession;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Maps a Voyager source id to the id of the Capell record it was imported as.
 *
 * Contributor converters receive it as their second argument, so a foreign key column such as
 * `page_id` can follow the page it points at. Entity types are the importer's own: `page`,
 * `post`, `user`, `role`, `permission` and `setting`.
 */
final readonly class VoyagerSourceKeyResolver
{
    private const array GLOBAL_ENTITIES = ['user', 'role', 'permission', 'setting'];

    public function __construct(private ImportSession $session, private DatabaseSourceManifest $source) {}

    /** The target id for an entity already imported from this source, or null when it has not been. */
    public function resolve(string $entityType, int|string|null $sourceId): int|string|null
    {
        if ($sourceId === null || $sourceId === '') {
            return null;
        }

        $siteScope = $this->session->target_type === 'site' && $this->session->target_id !== null ? 'site:' . $this->session->target_id : 'global';
        $scopes = in_array($entityType, self::GLOBAL_ENTITIES, true) ? ['global'] : [$siteScope];
        if ($this->source->writePlan?->executionMode === 'dedicated-process' && $entityType === 'user') {
            $plan = $this->source->writePlan;
            $mapping = DB::connection($plan->writerConnection)->table(TableName::resolve('import_source_keys'))->where('site_scope', 'global')
                ->where('source_environment', $this->session->source_environment)->where('entity_type', 'shared-user-reference')
                ->where('source_identity', $this->source->sourceIdentity)
                ->where('source_key_hash', hash('sha256', $this->source->sourceKey((string) $sourceId)))->first();
            $class = config('auth.providers.users.model');
            if ($mapping === null || ! is_string($class) || $mapping->target_class !== $class || (string) $mapping->target_id !== (string) $sourceId || ! DB::connection($plan->readerConnection)->table('users')->where('id', $sourceId)->exists()) {
                return null;
            }

            return $sourceId;
        }

        $mapping = DB::table(TableName::resolve('import_source_keys'))->whereIn('site_scope', $scopes)
            ->where('source_environment', $this->session->source_environment)->where('source_identity', $this->source->sourceIdentity)->where('entity_type', $entityType)
            ->where('source_key_hash', hash('sha256', $this->source->sourceKey((string) $sourceId)))->first();
        if ($mapping === null) {
            return null;
        }

        $targetId = $mapping->target_id;

        return is_string($targetId) && ctype_digit($targetId) ? (int) $targetId : (is_int($targetId) || is_string($targetId) ? $targetId : null);
    }

    /** @param list<int|string> $identity */
    public function resolveTable(string $table, array $identity, bool $global = false): int|string|null
    {
        if ($identity === [] || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $table) !== 1) {
            throw new InvalidArgumentException('A contributed source reference requires a table and composite identity.');
        }

        foreach ($identity as $part) {
            if ((! is_int($part) && ! is_string($part)) || $part === '') {
                throw new InvalidArgumentException('A contributed source identity must contain scalar parts.');
            }
        }

        $scope = $global || $this->session->target_type !== 'site' ? 'global' : 'site:' . $this->session->target_id;
        $mapping = DB::table(TableName::resolve('import_source_keys'))->where('site_scope', $scope)
            ->where('source_environment', $this->session->source_environment)->where('source_identity', $this->source->sourceIdentity)
            ->where('entity_type', 'table:' . $table)
            ->where('source_key_hash', hash('sha256', $this->source->sourceKey(json_encode([$table, $identity], JSON_THROW_ON_ERROR))))->first();
        if ($mapping === null) {
            return null;
        }

        return ctype_digit((string) $mapping->target_id) ? (int) $mapping->target_id : $mapping->target_id;
    }
}
