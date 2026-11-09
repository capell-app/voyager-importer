<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Spatie\LaravelSettings\Models\SettingsProperty;

final class InPlaceUnsafeCastSettingsProperty extends SettingsProperty
{
    protected $table = 'capell_settings';

    protected $casts = ['payload' => InPlaceUnsafeSettingsCast::class];
}
