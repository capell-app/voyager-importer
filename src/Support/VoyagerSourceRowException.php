<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Capell\MigrationAssistant\Contracts\SafeDatabaseFailureContext;
use Capell\MigrationAssistant\Contracts\SafeFailureMessage;
use LogicException;
use Throwable;

final class VoyagerSourceRowException extends LogicException implements SafeDatabaseFailureContext, SafeFailureMessage
{
    public function __construct(public readonly string $entity, public readonly string $sourceId, ?Throwable $previous = null)
    {
        parent::__construct('Source row could not be imported.', 0, $previous);
    }

    public static function wrap(string $entity, mixed $sourceId, Throwable $previous): self
    {
        $safeId = (is_int($sourceId) || is_string($sourceId)) && ctype_digit((string) $sourceId) ? (string) $sourceId : 'unknown';

        return new self($entity, $safeId, $previous);
    }

    /** @return array{entity: string, source_id: string} */
    public function safeFailureContext(): array
    {
        return ['entity' => $this->entity, 'source_id' => $this->sourceId];
    }
}
