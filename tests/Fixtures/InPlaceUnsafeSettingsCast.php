<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Override;

/** @implements CastsAttributes<mixed, mixed> */
final class InPlaceUnsafeSettingsCast implements CastsAttributes
{
    public static bool $invoked = false;

    /** @param array<string, mixed> $attributes */
    #[Override]
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        self::$invoked = true;

        return $value;
    }

    /** @param array<string, mixed> $attributes */
    #[Override]
    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        self::$invoked = true;

        return $value;
    }
}
