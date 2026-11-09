<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Support;

/** Narrow seam for no-clobber publication and filesystem failure tests. */
class ResourcePublicationFilesystem
{
    public function publish(string $source, string $destination): bool
    {
        return @link($source, $destination);
    }
}
