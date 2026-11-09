<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Capell\MigrationAssistant\Contracts\SafeFailureMessage;
use RuntimeException;

final class VoyagerImportConflictException extends RuntimeException implements SafeFailureMessage {}
