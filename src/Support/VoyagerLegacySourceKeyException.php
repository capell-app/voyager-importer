<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

use Capell\MigrationAssistant\Contracts\SafeFailureMessage;
use LogicException;

final class VoyagerLegacySourceKeyException extends LogicException implements SafeFailureMessage {}
