<?php

declare(strict_types=1);

namespace Capell\VoyagerImporter\Tests\Fixtures;

use Capell\Core\Models\Media;
use Capell\VoyagerImporter\Contracts\VoyagerDeclarativeImportContributor;
use Capell\VoyagerImporter\Data\VoyagerPlannedRecord;
use Capell\VoyagerImporter\Models\ImportedRolePermission;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Override;

/** Plans one setting from the fixture's Voyager settings table, one role permission pivot and site media files, using the reader only. */
final readonly class InPlaceDeclarativeContributor implements VoyagerDeclarativeImportContributor
{
    /**
     * @param  array{path: string, checksum: string, size: int}  $media
     * @param  class-string<Model>|null  $unregisteredClass  also plans one record of this class when given
     * @param  int|null  $mediaSiteId  plans the media record for this site instead of the run site when given
     * @param  list<array{path: string, checksum: string, size: int}>  $extraMedia  further site media files to plan
     */
    public function __construct(private int $roleId, private int $permissionId, private array $media, private ?string $unregisteredClass = null, private ?int $mediaSiteId = null, private array $extraMedia = []) {}

    /** @return list<string> */
    #[Override]
    public function configurationKeys(): array
    {
        return [];
    }

    /** @return list<VoyagerPlannedRecord> */
    #[Override]
    public function records(string $readerConnection, int $siteId): array
    {
        $records = [];
        foreach (DB::connection($readerConnection)->table('settings')->orderBy('id')->get() as $row) {
            [$group, $name] = explode('.', (string) $row->key, 2);
            $records[] = new VoyagerPlannedRecord('setting', (int) $row->id, InPlaceSettingsProperty::class, ['group' => $group, 'name' => $name, 'locked' => false, 'payload' => json_encode($row->value, JSON_THROW_ON_ERROR)]);
        }

        $records[] = new VoyagerPlannedRecord('role_permission', ['role', $this->roleId, 'permission', $this->permissionId], ImportedRolePermission::class, ['role_id' => $this->roleId, 'permission_id' => $this->permissionId], pivot: true);

        $records[] = new VoyagerPlannedRecord('media', $this->media['path'], Media::class, ['checksum' => $this->media['checksum'], 'size' => $this->media['size'], 'name' => 'Fixture photo'], siteId: $this->mediaSiteId ?? $siteId, mediaPath: $this->media['path']);

        foreach ($this->extraMedia as $index => $media) {
            $records[] = new VoyagerPlannedRecord('media', $media['path'], Media::class, ['checksum' => $media['checksum'], 'size' => $media['size'], 'name' => 'Fixture photo ' . ($index + 2)], siteId: $this->mediaSiteId ?? $siteId, mediaPath: $media['path']);
        }

        if ($this->unregisteredClass !== null) {
            $records[] = new VoyagerPlannedRecord('widget', 'unregistered', $this->unregisteredClass, ['name' => 'Unregistered']);
        }

        return $records;
    }
}
