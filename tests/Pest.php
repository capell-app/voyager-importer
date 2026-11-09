<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Tests\VoyagerImporterTestCase;

pest()->extend(VoyagerImporterTestCase::class)->group('voyager-importer')->in('.');
