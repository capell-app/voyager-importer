<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Manifest;

use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Override;

final class VoyagerImporterConsoleCommandContribution implements ExtensionContribution
{
    #[Override]
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }
}
