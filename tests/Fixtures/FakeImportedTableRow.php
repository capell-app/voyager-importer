<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

final class FakeImportedTableRow extends Model
{
    protected $table = 'synthetic_imported_rows';

    protected $fillable = ['title'];
}
