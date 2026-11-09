<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Illuminate\Database\Connection;

final class VoyagerMediaReferences
{
    public const string PATTERN = '~(?<![a-zA-Z0-9:/.])(?:(?:https?:)?//[^/\s"\'<>(),]+)?/storage/([^\s"\'<>(),]+)~i';

    public function sourceHost(Connection $connection): ?string
    {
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
