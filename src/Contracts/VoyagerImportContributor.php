<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Contracts;

interface VoyagerImportContributor
{
    /** @return array<string, string> Source table.column to destination field. */
    public function columns(): array;

    /** @return array<string, string> Source table to destination entity. */
    public function tables(): array;

    /** @return array<string, string> Source setting key to destination key. */
    public function settings(): array;

    /** @return array<string, string> Source template to destination template. */
    public function templates(): array;
}
