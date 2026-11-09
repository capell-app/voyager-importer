<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\DatabaseSourceIdentity;
use Capell\VoyagerImporter\Support\VoyagerLegacySourceKeyException;
use Illuminate\Support\Facades\DB;

final class RefuseLegacyVoyagerSourceKeysAction
{
    public function handle(ImportSession $session): void
    {
        $siteId = $session->target_type === 'site' ? $session->target_id : null;
        $sessions = ImportSession::query()->where('source_environment', 'voyager-db');
        if ($siteId === null) {
            $sessions->whereNull('target_type');
        } else {
            $sessions->where('target_type', 'site')->where('target_id', $siteId);
        }

        foreach ($sessions->cursor() as $previous) {
            $manifest = $previous->manifest;
            $identity = is_array($manifest) ? ($manifest['source_identity'] ?? null) : null;
            $label = is_array($manifest) ? ($manifest['source_label'] ?? null) : null;
            if (! is_string($identity) || preg_match('/\A[a-f0-9]{64}\z/', $identity) !== 1 || ! is_string($label) || $label === '' || ! hash_equals(DatabaseSourceIdentity::forLabel($label), $identity)) {
                throw new VoyagerLegacySourceKeyException('Legacy source sessions require reconciliation.');
            }
        }

        $scope = $siteId === null ? 'global' : 'site:' . $siteId;
        foreach (DB::table(TableName::resolve('import_source_keys'))->where('source_environment', 'voyager-db')->where('site_scope', $scope)->select('source_identity')->cursor() as $key) {
            if (! is_string($key->source_identity) || preg_match('/\A[a-f0-9]{64}\z/', $key->source_identity) !== 1) {
                throw new VoyagerLegacySourceKeyException('Legacy source keys require reconciliation.');
            }
        }
    }
}
