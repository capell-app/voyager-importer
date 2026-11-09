<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Data;

use Illuminate\Database\Eloquent\Model;

final readonly class SharedVoyagerUserReferencesData
{
    /**
     * @param  array<int|string, Model>  $users
     * @param  array<int|string, mixed>  $roleIds
     */
    public function __construct(public array $users, public array $roleIds, public int $linked, public int $skipped) {}
}
