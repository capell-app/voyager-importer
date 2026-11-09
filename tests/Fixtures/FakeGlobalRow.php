<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

final class FakeGlobalRow extends Model
{
    protected $table = 'synthetic_global_rows';

    protected $fillable = ['title'];
}
