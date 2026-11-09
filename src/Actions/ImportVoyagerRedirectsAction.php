<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Actions\Redirects\ValidateRedirectAction;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\MigrationAssistant\Data\DatabaseRollbackChange;
use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\MigrationAssistant\Support\SourceKeyImporter;
use Capell\VoyagerImporter\Data\VoyagerImportCounts;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;
use Capell\VoyagerImporter\Data\VoyagerPageImportResult;
use Capell\VoyagerImporter\Support\VoyagerSourceRowException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ImportVoyagerRedirectsAction
{
    public function handle(ImportSession $session, DatabaseSourceManifest $source, VoyagerImportOptions $options): VoyagerPageImportResult
    {
        $counts = new VoyagerImportCounts;
        $changes = [];
        if (! in_array('redirects', $source->tables, true)) {
            return new VoyagerPageImportResult($counts->toArray(), $changes);
        }
        if ($options->siteId === null || $session->target_type !== 'site' || $session->target_id !== $options->siteId) {
            throw new ImportRefusedException('A target site is required for redirects.');
        }
        $site = Site::query()->findOrFail($options->siteId);
        foreach (DB::connection($source->connection)->table('redirects')->orderBy('id')->cursor() as $row) {
            $id = $row->id ?? null;
            try {
                $from = $row->source ?? null;
                $to = $row->destination ?? null;
                if ((! is_int($id) && ! is_string($id)) || ! is_string($from) || ! is_string($to) || str_starts_with($from, '//') || preg_match('/[\\x00-\\x1F\\x7F]/', $from) === 1) {
                    throw new ImportRefusedException('A source redirect has invalid fields.');
                }
                $attributes = ['site_id' => $site->id, 'language_id' => $site->language_id, 'url' => $from, 'target_url' => $to, 'status_code' => 301, 'type' => UrlTypeEnum::Redirect->value, 'status' => true, 'is_manual' => true];
                $result = resolve(SourceKeyImporter::class)->import(
                    $session,
                    'redirect',
                    $source->sourceKey((string) $id),
                    $attributes,
                    PageUrl::class,
                    static function (PageUrl $target) use ($attributes, $site, $from, $to): PageUrl {
                        $key = $target->getKey();
                        $exclude = is_int($key) ? $key : null;
                        $validation = ValidateRedirectAction::run($from, $to, $site->id, $site->language_id, $exclude, 301);
                        if ($validation['errors'] !== []) {
                            throw new ImportRefusedException('A source redirect cannot be safely imported.');
                        }
                        $target->forceFill($attributes)->save();

                        return $target;
                    },
                );
                $counts->record($result->outcome);
                if (in_array($result->outcome, ['created', 'updated'], true)) {
                    $target = PageUrl::query()->withoutGlobalScopes()->findOrFail($result->targetId);
                    $changes[] = new DatabaseRollbackChange($target, $result->beforeImage, $result);
                }
            } catch (Throwable $exception) {
                throw VoyagerSourceRowException::wrap('redirects', $id, $exception);
            }
        }

        return new VoyagerPageImportResult($counts->toArray(), $changes);
    }
}
