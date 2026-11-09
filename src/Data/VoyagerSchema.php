<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Data;

final readonly class VoyagerSchema
{
    public function __construct(
        public bool $settingsGroup,
        public bool $menuItemParameters,
        public bool $dataTypeDetails,
        public bool $userRoles,
        public bool $permissionGroups,
    ) {}
}
