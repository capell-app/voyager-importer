<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Data;

use Capell\VoyagerImporter\Actions\PreviewVoyagerAction;
use InvalidArgumentException;

final readonly class VoyagerImportOptions
{
    /** @param list<string> $only
     * @param  array<string, string>  $localeMap
     * @param  array<string, string>  $roleMap
     */
    private function __construct(public array $only, public array $localeMap, public bool $publishFromSourceStatus, public ?int $siteId, public bool $skipUnmapped, public array $roleMap, public ?string $postUrlPrefix, public bool $repointSource, public bool $newSource, public string $urlConflict = 'fail', public ?string $pageLayout = null, public ?string $pageBlueprint = null, public ?string $articleLayout = null, public ?string $articleBlueprint = null, public ?string $sourceHost = null) {}

    public static function fromArray(mixed $payload): self
    {
        if (! is_array($payload) || ! isset($payload['only']) || ! is_array($payload['only']) || ! array_is_list($payload['only']) || $payload['only'] === []) {
            throw new InvalidArgumentException('Invalid Voyager import options.');
        }
        $selected = [];
        foreach ($payload['only'] as $entity) {
            if (! is_string($entity) || ! in_array($entity, PreviewVoyagerAction::ENTITIES, true) || in_array($entity, $selected, true)) {
                throw new InvalidArgumentException('Invalid Voyager import entity.');
            }
            $selected[] = $entity;
        }

        $localeMap = $payload['locale_map'] ?? [];
        $publish = $payload['publish_from_source_status'] ?? false;
        $siteId = $payload['site_id'] ?? null;
        $skipUnmapped = $payload['skip_unmapped'] ?? false;
        $roleMap = $payload['role_map'] ?? [];
        $postUrlPrefix = $payload['post_url_prefix'] ?? null;
        $urlConflict = $payload['url_conflict'] ?? 'fail';
        $repoint = $payload['repoint_source'] ?? false;
        $newSource = $payload['new_source'] ?? false;
        if (! in_array($urlConflict, ['fail', 'skip'], true) || ! is_array($localeMap) || ! is_array($roleMap) || ! is_bool($publish) || ! is_bool($skipUnmapped) || ! is_bool($repoint) || ! is_bool($newSource) || ($siteId !== null && (! is_int($siteId) || $siteId < 1)) || ($postUrlPrefix !== null && (! is_string($postUrlPrefix) || preg_match('~\A/(?:[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*)?\z~D', $postUrlPrefix) !== 1))) {
            throw new InvalidArgumentException('Invalid Voyager import options.');
        }
        $sourceHost = $payload['source_host'] ?? null;
        if ($sourceHost !== null && (! is_string($sourceHost) || preg_match('/\A[a-z0-9.\[\]:-]{1,255}\z/D', $sourceHost) !== 1)) {
            throw new InvalidArgumentException('Invalid Voyager import options.');
        }
        $keys = [];
        foreach (['page_layout', 'page_blueprint', 'article_layout', 'article_blueprint'] as $name) {
            $value = $payload[$name] ?? null;
            if ($value !== null && (! is_string($value) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,99}\z/D', $value) !== 1)) {
                throw new InvalidArgumentException('Invalid Voyager import options.');
            }
            $keys[$name] = $value;
        }
        $validatedMap = [];
        foreach ($localeMap as $source => $language) {
            if (! is_string($source) || ! is_string($language) || preg_match('/\A[A-Za-z0-9_-]+\z/D', $source) !== 1 || preg_match('/\A[A-Za-z0-9_-]+\z/D', $language) !== 1) {
                throw new InvalidArgumentException('Invalid Voyager locale mapping.');
            }
            $validatedMap[$source] = $language;
        }

        $validatedRoles = [];
        foreach ($roleMap as $source => $target) {
            if (! is_string($source) || ! is_string($target) || $source === '' || $target === '') {
                throw new InvalidArgumentException('Invalid Voyager role mapping.');
            }
            $validatedRoles[$source] = $target;
        }

        return new self(array_values(array_intersect(PreviewVoyagerAction::ENTITIES, $selected)), $validatedMap, $publish, $siteId, $skipUnmapped, $validatedRoles, $postUrlPrefix, $repoint, $newSource, $urlConflict, $keys['page_layout'], $keys['page_blueprint'], $keys['article_layout'], $keys['article_blueprint'], $sourceHost);
    }

    /** @return array{only: list<string>, locale_map?: array<string, string>, publish_from_source_status?: bool, site_id?: int, skip_unmapped?: bool, role_map?: array<string, string>, post_url_prefix?: string, repoint_source?: bool, new_source?: bool, url_conflict?: string, page_layout?: string, page_blueprint?: string, article_layout?: string, article_blueprint?: string, source_host?: string} */
    public function toArray(): array
    {
        $result = ['only' => $this->only];
        if ($this->localeMap !== []) {
            $result['locale_map'] = $this->localeMap;
        }
        if ($this->siteId !== null) {
            $result['site_id'] = $this->siteId;
        }
        if ($this->roleMap !== []) {
            $result['role_map'] = $this->roleMap;
        }
        if ($this->postUrlPrefix !== null) {
            $result['post_url_prefix'] = $this->postUrlPrefix;
        }
        if ($this->skipUnmapped) {
            $result['skip_unmapped'] = true;
        }
        if ($this->publishFromSourceStatus) {
            $result['publish_from_source_status'] = true;
        }
        if ($this->repointSource) {
            $result['repoint_source'] = true;
        }
        if ($this->newSource) {
            $result['new_source'] = true;
        }
        if ($this->urlConflict !== 'fail') {
            $result['url_conflict'] = $this->urlConflict;
        }
        if ($this->sourceHost !== null) {
            $result['source_host'] = $this->sourceHost;
        }
        foreach (['page_layout' => $this->pageLayout, 'page_blueprint' => $this->pageBlueprint, 'article_layout' => $this->articleLayout, 'article_blueprint' => $this->articleBlueprint] as $name => $value) {
            if ($value !== null) {
                $result[$name] = $value;
            }
        }

        return $result;
    }
}
