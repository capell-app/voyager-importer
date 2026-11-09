<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\VoyagerImporter\Support\VoyagerImportConflictException;
use Capell\VoyagerImporter\Support\VoyagerUserEmailIndex;
use Illuminate\Database\Eloquent\Model;

final class EnsureVoyagerUserEmailSafeAction
{
    public function handle(Model $target, string $email, VoyagerUserEmailIndex $index): void
    {
        $existing = $target->getAttribute('email');
        if ($target->exists && (! is_string($existing) || $existing !== $email)) {
            throw new VoyagerImportConflictException('Source user email differs from the mapped user.');
        }
        $key = $target->exists ? $target->getKey() : null;
        if ($index->isTaken($email, is_int($key) || is_string($key) ? $key : null)) {
            throw new VoyagerImportConflictException('Source user email already belongs to another user.');
        }
    }
}
