<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Override;
use Spatie\LaravelSettings\Models\SettingsProperty;

/** Adapts Spatie's documented repository table option to repeatable model construction and rollback. */
final class ConfiguredVoyagerSettingsProperty extends SettingsProperty
{
    #[Override]
    public function getTable(): string
    {
        $repository = config('settings.default_repository', 'database');
        $table = is_string($repository) ? config('settings.repositories.' . $repository . '.table') : null;

        return is_string($table) && $table !== '' ? $table : parent::getTable();
    }
}
