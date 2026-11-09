<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Exceptions;

use Capell\MigrationAssistant\Contracts\SafeFailureMessage;
use LogicException;

final class DuplicateContributorIdentityException extends LogicException implements SafeFailureMessage {}
