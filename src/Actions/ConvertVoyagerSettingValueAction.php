<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use InvalidArgumentException;
use JsonException;

final class ConvertVoyagerSettingValueAction
{
    public function handle(string $type, mixed $value): mixed
    {
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException('Invalid Voyager setting value.');
        }

        return match ($type) {
            'text', 'text_area', 'rich_text', 'rich_text_box', 'code', 'code_editor', 'select', 'select_dropdown', 'radio_btn', 'radio', 'image' => $value,
            'checkbox' => $this->checkbox($value),
            'file' => $this->file($value),
            default => throw new InvalidArgumentException('Unsupported Voyager setting type.'),
        };
    }

    private function checkbox(?string $value): bool
    {
        return match (strtolower($value ?? '')) {
            '1', 'true', 'on' => true,
            '', '0', 'false', 'off' => false,
            default => throw new InvalidArgumentException('Invalid Voyager checkbox value.'),
        };
    }

    private function file(?string $value): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }
        try {
            $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $value;
        }

        return is_array($decoded) ? $decoded : $value;
    }
}
