<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/** A timestamped destination model that is deliberately not a registered rollback target. */
final class InPlaceUnregisteredWidget extends Model
{
    protected $table = 'capell_unregistered_widgets';
}
