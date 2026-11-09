<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

final class FakePageRef extends Model
{
    protected $table = 'synthetic_page_refs';

    protected $fillable = ['title', 'page_id'];
}
