<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Exceptions;

use LogicException;

/** One file of the old site cannot come over, for a reason that running the import again does not change. */
final class VoyagerFileLeftOutException extends LogicException {}
