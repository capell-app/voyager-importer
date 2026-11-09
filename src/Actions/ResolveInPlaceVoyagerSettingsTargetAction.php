<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;
use Capell\VoyagerImporter\Support\ConfiguredVoyagerSettingsProperty;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;

final class ResolveInPlaceVoyagerSettingsTargetAction
{
    /** @return class-string<SettingsProperty> */
    public function handle(string $writer): string
    {
        $repository = config('settings.default_repository', 'database');
        $configuration = is_string($repository) ? config('settings.repositories.' . $repository) : null;
        if (! is_array($configuration) || ($configuration['type'] ?? null) !== DatabaseSettingsRepository::class || (($configuration['connection'] ?? null) !== null && $configuration['connection'] !== $writer)) {
            throw InPlaceDatabaseRefusalReason::Unsupported->exception('In-place settings require a database repository on the restricted writer.');
        }
        $class = $configuration['model'] ?? SettingsProperty::class;
        if (! is_string($class) || ($class !== SettingsProperty::class && ! is_subclass_of($class, SettingsProperty::class))) {
            throw InPlaceDatabaseRefusalReason::Unsupported->exception('Unsupported in-place settings model.');
        }
        if ($class === SettingsProperty::class && is_string($configuration['table'] ?? null) && $configuration['table'] !== 'settings') {
            $class = ConfiguredVoyagerSettingsProperty::class;
        }
        $reflection = new ReflectionClass($class);
        foreach ($reflection->getMethods() as $method) {
            if (! in_array($method->getDeclaringClass()->getName(), [Model::class, SettingsProperty::class, ConfiguredVoyagerSettingsProperty::class], true)) {
                throw InPlaceDatabaseRefusalReason::Unsupported->exception('Custom settings methods are not yet supported for in-place execution.');
            }
        }
        foreach ($reflection->getProperties() as $property) {
            if (! in_array($property->getDeclaringClass()->getName(), [Model::class, SettingsProperty::class, ConfiguredVoyagerSettingsProperty::class], true) && ! in_array($property->getName(), ['table', 'connection'], true)) {
                throw InPlaceDatabaseRefusalReason::Unsupported->exception('Custom settings properties and casts are not yet supported for in-place execution.');
            }
        }
        $model = new $class;
        if ((is_string($configuration['table'] ?? null) && $configuration['table'] !== $model->getTable()) || ($model->getConnectionName() !== null && $model->getConnectionName() !== $writer)) {
            throw InPlaceDatabaseRefusalReason::PlanChanged->exception('The actual settings model does not match its configured destination.');
        }

        return $class;
    }
}
