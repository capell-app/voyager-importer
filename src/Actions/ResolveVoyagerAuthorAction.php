<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Actions;

use Capell\MigrationAssistant\Data\DatabaseSourceManifest;
use Capell\MigrationAssistant\Models\ImportSession;
use Capell\VoyagerImporter\Support\VoyagerSourceKeyResolver;
use Illuminate\Database\Eloquent\Model;

/**
 * Maps a source `author_id` to the imported user. Capell's page models carry no author of their own, so the
 * destination is only written when the model has an `author_id` column; otherwise the value is reported.
 */
final class ResolveVoyagerAuthorAction
{
    /** @var array<string, bool> whether a table has an author_id column, remembered per connection and table so one import asks once */
    private array $authorColumns = [];

    /** @return array{attributes: array<string, int|string>, report: ?string} */
    public function handle(string $entity, int|string $sourceId, mixed $authorId, Model $model, ImportSession $session, DatabaseSourceManifest $source): array
    {
        $label = $entity . ':' . $sourceId . ':author_id';
        if ($authorId === null || $authorId === '' || (! is_int($authorId) && ! is_string($authorId))) {
            return ['attributes' => [], 'report' => null];
        }
        if (! $this->hasAuthorColumn($model)) {
            return ['attributes' => [], 'report' => $label];
        }
        $userId = (new VoyagerSourceKeyResolver($session, $source))->resolve('user', $authorId);
        if ($userId === null) {
            return ['attributes' => [], 'report' => $label . ' unresolved'];
        }

        return ['attributes' => ['author_id' => $userId], 'report' => null];
    }

    private function hasAuthorColumn(Model $model): bool
    {
        $connection = $model->getConnection();
        $key = $connection->getName() . '.' . $model->getTable();

        return $this->authorColumns[$key] ??= $connection->getSchemaBuilder()->hasColumn($model->getTable(), 'author_id');
    }
}
