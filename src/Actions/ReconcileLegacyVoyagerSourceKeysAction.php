<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Support\TableName;
use Capell\MigrationAssistant\Actions\RegisterDatabaseSourceLabelAction;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\DatabaseSourceIdentity;
use Capell\VoyagerImporter\Support\VoyagerLegacySourceKeyException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The way out of {@see RefuseLegacyVoyagerSourceKeysAction}.
 *
 * Legacy provenance keyed each source row by the connection alias the operator used (`alias:id`), so the keys
 * say nothing about which database produced them. The operator names that alias and the source label of the
 * database that really produced the rows. Every legacy key is then matched, by hash, against the keys the
 * source rows would have had under that alias and is re-keyed to the label's identity. The operator's
 * assertion is only trusted as far as the hashes confirm it: a key that no source row reproduces is left
 * alone and reported, and execution stays refused until it is resolved or, with `forgetUnmatched`, forgotten.
 *
 * Legacy sessions in the scope have the label's identity stamped into their manifest. Nothing is written
 * unless `execute` is true; the result describes what would change either way.
 */
final class ReconcileLegacyVoyagerSourceKeysAction
{
    /** Source tables whose id is the key of the row, in the order they are tried. */
    private const array ID_TABLES = ['users', 'roles', 'permissions', 'settings', 'pages', 'posts', 'menus', 'redirects'];

    /**
     * @return array{sessions: int, rekeyed: int, unmatched: int, forgotten: int, collisions: int, executed: bool}
     */
    public function handle(Connection $source, string $connection, string $alias, string $label, ?int $siteId, bool $execute, bool $forgetUnmatched): array
    {
        $identity = DatabaseSourceIdentity::forLabel($label);
        $scope = $siteId === null ? 'global' : 'site:' . $siteId;
        $candidates = $this->candidateKeys($source);
        /** @var array<string, string> $legacyHashes legacy key hash => source key */
        $legacyHashes = [];
        foreach ($candidates as $key) {
            $legacyHashes[hash('sha256', $alias . ':' . $key)] = $key;
        }

        $result = ['sessions' => 0, 'rekeyed' => 0, 'unmatched' => 0, 'forgotten' => 0, 'collisions' => 0, 'executed' => $execute];

        $work = function () use ($identity, $scope, $legacyHashes, $siteId, $label, $connection, $execute, $forgetUnmatched, &$result): void {
            if ($execute) {
                resolve(RegisterDatabaseSourceLabelAction::class)->handle($label, $connection, false, false);
            }

            $legacy = DB::table(TableName::resolve('import_source_keys'))->where('source_environment', 'voyager-db')->where('site_scope', $scope)
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($legacy as $row) {
                $current = $row->source_identity ?? null;
                if (is_string($current) && preg_match('/\A[a-f0-9]{64}\z/', $current) === 1) {
                    continue;
                }

                $key = $legacyHashes[$row->source_key_hash] ?? null;
                if ($key === null) {
                    $result['unmatched']++;
                    if ($forgetUnmatched) {
                        $result['forgotten']++;
                        if ($execute) {
                            DB::table(TableName::resolve('import_source_keys'))->where('id', $row->id)->delete();
                        }
                    }

                    continue;
                }

                $newHash = hash('sha256', $identity . ':' . $key);
                $taken = DB::table(TableName::resolve('import_source_keys'))->where('site_scope', $scope)->where('source_environment', 'voyager-db')
                    ->where('entity_type', $row->entity_type)->where('source_key_hash', $newHash)->exists();
                if ($taken) {
                    // The re-keyed identity already holds this entity: a different row, not an unknown one, so it is
                    // reported on its own and never forgotten.
                    $result['collisions']++;

                    continue;
                }

                $result['rekeyed']++;
                if ($execute) {
                    DB::table(TableName::resolve('import_source_keys'))->where('id', $row->id)->update(['source_key_hash' => $newHash, 'source_identity' => $identity, 'updated_at' => now()]);
                }
            }

            foreach ($this->legacySessions($siteId) as $session) {
                $result['sessions']++;
                if ($execute) {
                    $manifest = $session->manifest;
                    $session->forceFill(['manifest' => [...(is_array($manifest) ? $manifest : []), 'source_identity' => $identity, 'source_label' => $label]])->save();
                }
            }

            if ($execute) {
                $this->assertReconciled($siteId);
            }
        };

        if ($execute) {
            DB::transaction($work);
        } else {
            $work();
        }

        return $result;
    }

    /** @return list<string> */
    private function candidateKeys(Connection $source): array
    {
        $schema = $source->getSchemaBuilder();
        $keys = [];
        foreach (self::ID_TABLES as $table) {
            if (! $schema->hasTable($table) || ! $schema->hasColumn($table, 'id')) {
                continue;
            }

            foreach ($source->table($table)->pluck('id') as $id) {
                if (is_int($id) || is_string($id)) {
                    $keys[] = (string) $id;
                }
            }
        }

        if ($schema->hasTable('translations') && $schema->hasColumn('translations', 'table_name') && $schema->hasColumn('translations', 'foreign_key') && $schema->hasColumn('translations', 'locale')) {
            foreach ($source->table('translations')->select(['table_name', 'foreign_key', 'locale'])->distinct()->cursor() as $row) {
                if (is_string($row->table_name ?? null) && (is_string($row->foreign_key ?? null) || is_int($row->foreign_key ?? null)) && is_string($row->locale ?? null)) {
                    $keys[] = json_encode([$row->table_name, (string) $row->foreign_key, $row->locale], JSON_THROW_ON_ERROR);
                }
            }
        }

        array_push($keys, ...resolve(DiscoverVoyagerMediaAction::class)->handle($source));

        return array_values(array_unique($keys));
    }

    /** @return iterable<ImportSession> */
    private function legacySessions(?int $siteId): iterable
    {
        $sessions = ImportSession::query()->where('source_environment', 'voyager-db');
        if ($siteId === null) {
            $sessions->whereNull('target_type');
        } else {
            $sessions->where('target_type', 'site')->where('target_id', $siteId);
        }

        foreach ($sessions->cursor() as $session) {
            $manifest = $session->manifest;
            $identity = is_array($manifest) ? ($manifest['source_identity'] ?? null) : null;
            $label = is_array($manifest) ? ($manifest['source_label'] ?? null) : null;
            if (! is_string($identity) || preg_match('/\A[a-f0-9]{64}\z/', $identity) !== 1 || ! is_string($label) || $label === '' || ! hash_equals(DatabaseSourceIdentity::forLabel($label), $identity)) {
                yield $session;
            }
        }
    }

    /** Confirms the refusal no longer applies, so a half-reconciled scope rolls back instead of being committed. */
    private function assertReconciled(?int $siteId): void
    {
        $probe = new ImportSession(['source_environment' => 'voyager-db', 'target_type' => $siteId === null ? null : 'site', 'target_id' => $siteId]);
        try {
            resolve(RefuseLegacyVoyagerSourceKeysAction::class)->handle($probe);
        } catch (VoyagerLegacySourceKeyException) {
            throw new ImportRefusedException((string) __('capell-voyager-importer::commands.reconcile_incomplete'));
        }
    }
}
