<?php

declare(strict_types=1);

return [
    // Explicit profiles for the experimental settings-only path on MariaDB 10.11 or 11.8.
    // The logical/default source is used only for complete metadata inspection.
    'in_place' => [
        'reader_connection' => null,
        'writer_connection' => null,
        'inspector_connection' => null,
    ],
];
