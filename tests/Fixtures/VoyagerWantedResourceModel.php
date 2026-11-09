<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class VoyagerWantedResourceModel extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $table = 'wanted_widgets';
}
