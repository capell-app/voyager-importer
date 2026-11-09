<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Data;

final readonly class VoyagerMediaWrite
{
    public function __construct(public string $disk, public string $path, public int $device, public int $inode) {}
}
