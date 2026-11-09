<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Override;
use RuntimeException;

final class ImportedRolePermission extends Model
{
    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    public $timestamps = false;

    #[Override]
    public function getTable(): string
    {
        $table = config('permission.table_names.role_has_permissions', 'role_has_permissions');
        if (! is_string($table) || $table === '') {
            throw new RuntimeException('A configured permission pivot table is required.');
        }

        return $table;
    }
}
