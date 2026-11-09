<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Data;

final readonly class VoyagerMenuItem
{
    public function __construct(public string $id, public ?string $parentId, public string $title, public string $url, public ?string $target = null) {}
}
