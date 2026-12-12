<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Capell\MigrationAssistant\Exceptions\ImportRefusedException;
use Illuminate\Database\Connection;
use LogicException;

final class VoyagerRoleSafety
{
    public function isPrivileged(string $name): bool
    {
        $reserved = ['admin', 'super_admin', 'developer'];
        $roles = config('capell.roles', []);
        if (is_array($roles)) {
            foreach ($roles as $role) {
                if (is_string($role) && $role !== '') {
                    $reserved[] = $role;
                }
            }
        }
        $shield = config('filament-shield.super_admin.name');
        if (is_string($shield) && $shield !== '') {
            $reserved[] = $shield;
        }
        foreach ($reserved as $role) {
            if (mb_strtolower(trim($role)) === mb_strtolower(trim($name))) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $mapping */
    public function target(string $source, array $mapping): string
    {
        $mapped = $mapping[$source] ?? null;
        if ($this->isPrivileged($source) && $mapped === null) {
            throw new ImportRefusedException('A privileged source role needs an explicit non-privileged mapping.');
        }
        $target = $mapped ?? $source;
        if ($target === '' || $this->isPrivileged($target)) {
            throw new ImportRefusedException('A destination role is privileged or invalid.');
        }

        return $target;
    }

    /** @param array<string, string> $mapping
     * @return list<string>
     */
    public function refused(Connection $connection, array $mapping): array
    {
        if (! $connection->getSchemaBuilder()->hasTable('roles')) {
            return [];
        }
        $refused = [];
        foreach ($connection->table('roles')->orderBy('id')->cursor() as $role) {
            $name = $role->name ?? null;
            if (! is_string($name)) {
                continue;
            }
            try {
                $this->target($name, $mapping);
            } catch (LogicException) {
                $refused[] = $name;
            }
        }

        return $refused;
    }
}
