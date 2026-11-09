<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use LogicException;

final class VoyagerTestValues
{
    public static function sessionUuid(mixed $data): string
    {
        if (! is_array($data) || ! is_string($data['session'] ?? null) || $data['session'] === '') {
            throw new LogicException('Expected an import session UUID in the JSON report.');
        }

        return $data['session'];
    }

    public static function decodeJson(mixed $value): mixed
    {
        if (! is_string($value)) {
            throw new LogicException('Expected a JSON string.');
        }

        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function png(): string
    {
        $value = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC', true);
        if ($value === false) {
            throw new LogicException('Invalid PNG fixture.');
        }

        return $value;
    }

    public static function nextIntegerId(mixed $value): int
    {
        if ($value === null) {
            return 1;
        }
        if (is_int($value)) {
            return $value + 1;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value + 1;
        }

        throw new LogicException('Expected a numeric identifier.');
    }
}
