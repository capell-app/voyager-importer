<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\VoyagerImporter\Data\VoyagerImportOptions;

/**
 * Finds the layout and blueprint imported pages or articles are created with: the one named by the operator's
 * option, otherwise the site default (pages) or the `article` key (articles).
 */
final class ResolveVoyagerLayoutTargetsAction
{
    /** @return array{layout: ?Layout, blueprint: ?Blueprint} */
    public function handle(Site $site, VoyagerImportOptions $options, bool $article): array
    {
        $layoutKey = $article ? ($options->articleLayout ?? 'article') : $options->pageLayout;
        $blueprintKey = $article ? ($options->articleBlueprint ?? 'article') : $options->pageBlueprint;
        $layoutQuery = Layout::query()->orderBy('id');
        $layoutQuery = $layoutKey === null ? $layoutQuery->where('default', true) : $layoutQuery->where('key', $layoutKey);
        $layout = (clone $layoutQuery)->where('site_id', $site->id)->first()
            ?? $layoutQuery->whereNull('site_id')->first();
        $blueprintQuery = Blueprint::query()->pageType();
        $blueprint = ($blueprintKey === null ? $blueprintQuery->default() : $blueprintQuery->where('key', $blueprintKey))->first();

        return [
            'layout' => $layout instanceof Layout ? $layout : null,
            'blueprint' => $blueprint instanceof Blueprint ? $blueprint : null,
        ];
    }

    /**
     * What is missing for the selected entities, as translated descriptions naming the option to pass.
     *
     * @param  list<string>  $only  selected entities; empty means all
     * @param  list<string>|null  $sourceTables  when given, entities whose source table is absent are not checked
     * @return list<string>
     */
    public function missing(Site $site, VoyagerImportOptions $options, array $only, bool $blogEnabled, ?array $sourceTables = null): array
    {
        $missing = [];
        foreach ([['pages', false], ['posts', true]] as [$entity, $article]) {
            if (($only !== [] && ! in_array($entity, $only, true)) || ($article && ! $blogEnabled) || ($sourceTables !== null && ! in_array($entity, $sourceTables, true))) {
                continue;
            }
            $targets = $this->handle($site, $options, $article);
            $layoutKey = $article ? ($options->articleLayout ?? 'article') : $options->pageLayout;
            $blueprintKey = $article ? ($options->articleBlueprint ?? 'article') : $options->pageBlueprint;
            $prefix = $article ? 'article' : 'page';
            if ($targets['layout'] === null) {
                $missing[] = (string) __('capell-voyager-importer::commands.missing_layout', ['kind' => $prefix, 'key' => $layoutKey ?? (string) __('capell-voyager-importer::commands.default_key'), 'option' => '--' . $prefix . '-layout']);
            }
            if ($targets['blueprint'] === null) {
                $missing[] = (string) __('capell-voyager-importer::commands.missing_blueprint', ['kind' => $prefix, 'key' => $blueprintKey ?? (string) __('capell-voyager-importer::commands.default_key'), 'option' => '--' . $prefix . '-blueprint']);
            }
        }

        return $missing;
    }
}
