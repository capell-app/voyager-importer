<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Spatie\LaravelSettings\Models\SettingsProperty;

final class InPlaceSettingsProperty extends SettingsProperty
{
    protected $table = 'capell_settings';
}
