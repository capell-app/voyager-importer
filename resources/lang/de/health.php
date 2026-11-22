<?php

declare(strict_types=1);

return [
    'contract' => [
        'label' => 'Voyager Importer: Import-Executor kompatibel',
        'passed' => 'Der Voyager-Datenbank-Executor implementiert den Import-Sitzungsvertrag des Migration Assistant.',
        'failed' => 'Der Voyager-Datenbank-Executor implementiert den Import-Sitzungsvertrag des Migration Assistant nicht.',
        'remediation' => 'Aktualisieren Sie Voyager Importer und Migration Assistant auf kompatible Versionen.',
    ],
    'executor' => [
        'label' => 'Voyager Importer: Datenbank-Executor verfügbar',
        'passed' => 'Der Voyager-Datenbank-Executor kann aufgelöst werden, sodass der Migration Assistant Voyager-Datenbankimporte ausführen kann.',
        'failed' => 'Der Voyager-Datenbank-Executor konnte nicht aufgelöst werden, sodass Voyager-Datenbankimporte nicht ausgeführt werden können.',
        'remediation' => 'Stellen Sie sicher, dass VoyagerImporterServiceProvider nach dem Migration Assistant geladen wird und dass der Anwendungscontainer den Executor erstellen kann.',
    ],
];
