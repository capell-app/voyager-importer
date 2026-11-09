<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Data;

use Capell\VoyagerImporter\Support\VoyagerSourceKeyResolver;
use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class VoyagerTableImportDefinition
{
    /**
     * @param  list<string>  $identityColumns
     * @param  class-string<Model>  $targetClass
     * @param  array<string, string>  $fields
     * @param  array<string, Closure(mixed, VoyagerSourceKeyResolver): mixed>  $converters
     */
    public function __construct(public string $sourceTable, public array $identityColumns, public string $targetClass, public array $fields, public bool $siteScoped, public array $converters = [])
    {
        if ($identityColumns === [] || count(array_unique($identityColumns)) !== count($identityColumns)) {
            throw new InvalidArgumentException('A contributor table must have distinct identity columns.');
        }
    }
}
