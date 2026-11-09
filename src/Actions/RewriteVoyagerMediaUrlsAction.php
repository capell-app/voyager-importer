<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\VoyagerImporter\Support\VoyagerMediaReferences;

final class RewriteVoyagerMediaUrlsAction
{
    /** @param array<string, string> $urls Source paths to imported URLs. */
    public function html(string $html, array $urls, ?string $sourceHost = null): string
    {
        $rewritten = preg_replace_callback(
            VoyagerMediaReferences::PATTERN,
            static fn (array $match): string => resolve(VoyagerMediaReferences::class)->belongsToSource($match[0], $sourceHost) ? ($urls[$match[1]] ?? $match[0]) : $match[0],
            $html,
        );

        return is_string($rewritten) ? $rewritten : $html;
    }

    /** @param array<string, string> $urls Source paths to imported URLs. */
    public function json(string $json, array $urls, ?string $sourceHost = null): string
    {
        $value = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $rewrite = static function (mixed $item, int|string|null $key = null) use (&$rewrite, $urls, $sourceHost): mixed {
            if (is_array($item)) {
                foreach ($item as $key => $child) {
                    $item[$key] = $rewrite($child, $key);
                }

                return $item;
            }
            if (! is_string($item) || (! str_contains($item, '/storage/') && ! is_int($key) && ! in_array($key, ['image', 'images', 'path', 'download_link', 'url'], true))) {
                return $item;
            }
            if (str_contains($item, '/storage/')) {
                $rewritten = resolve(self::class)->html($item, $urls, $sourceHost);
                if ($rewritten !== $item) {
                    return $rewritten;
                }
            }
            if (preg_match('~^(?:https?:)?//~i', $item) === 1) {
                if (! resolve(VoyagerMediaReferences::class)->belongsToSource($item, $sourceHost)) {
                    return $item;
                }
                $parsedPath = parse_url(str_starts_with($item, '//') ? 'https:' . $item : $item, PHP_URL_PATH);
                if (! is_string($parsedPath) || ! str_starts_with($parsedPath, '/storage/')) {
                    return $item;
                }
                $path = substr($parsedPath, strlen('/storage/'));
            } else {
                $path = str_starts_with($item, '/storage/') ? substr($item, strlen('/storage/')) : $item;
            }

            return $urls[$path] ?? $item;
        };

        return json_encode($rewrite($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
