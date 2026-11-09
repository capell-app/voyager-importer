<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class VoyagerOtherModel extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $table = 'other_widgets';
}
