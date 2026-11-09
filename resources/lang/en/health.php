<?php

declare(strict_types=1);

return [
    'contract' => [
        'label' => 'Voyager Importer: import executor compatible',
        'passed' => 'The Voyager database executor implements the Migration Assistant import-session contract.',
        'failed' => 'The Voyager database executor does not implement the Migration Assistant import-session contract.',
        'remediation' => 'Update Voyager Importer and Migration Assistant to compatible versions.',
    ],
    'executor' => [
        'label' => 'Voyager Importer: database executor available',
        'passed' => 'The Voyager database executor can be resolved, so Migration Assistant can run Voyager database imports.',
        'failed' => 'The Voyager database executor could not be resolved, so Voyager database imports cannot run.',
        'remediation' => 'Ensure VoyagerImporterServiceProvider is loaded after Migration Assistant and that the application container can build the executor.',
    ],
];
