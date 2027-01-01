<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Illuminate\Database\Connection;

final class VoyagerMediaReferences
{
    public const string PATTERN = '~(?<![a-zA-Z0-9:/.])(?:(?:https?:)?//[^/\s"\'<>(),]+)?/storage/([^\s"\'<>(),]+)~i';

    /** The host in an address such as https://www.example.com, or null when it is no web address. */
    public static function hostOf(string $url): ?string
    {
        $host = preg_match('~\Ahttps?://~i', $url) === 1 ? parse_url($url, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    /**
     * Voyager's editor stores a picture with the full address of its site, which is in no table of a usual install. So the
     * operator names it, and a `site.url` setting is only the fallback.
     */
    public function sourceHost(Connection $connection, ?string $named = null): ?string
    {
        if ($named !== null) {
            return $named;
        }

        $schema = $connection->getSchemaBuilder();
        if (! $schema->hasTable('settings') || ! $schema->hasColumn('settings', 'key') || ! $schema->hasColumn('settings', 'value')) {
            return null;
        }
        $value = $connection->table('settings')->where('key', 'site.url')->value('value');
        if (! is_string($value)) {
            return null;
        }
        $host = parse_url($value, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    public function belongsToSource(string $reference, ?string $host): bool
    {
        if (str_starts_with($reference, '/storage/')) {
            return true;
        }
        $url = str_starts_with($reference, '//') ? 'https:' . $reference : $reference;
        $referenceHost = parse_url($url, PHP_URL_HOST);

        return $host !== null && is_string($referenceHost) && strtolower($referenceHost) === $host;
    }

    public function looksLikePath(string $value): bool
    {
        return str_contains($value, '/storage/') || preg_match('~\.[A-Za-z0-9]{1,8}(?:[?#].*)?\z~D', $value) === 1;
    }
}
