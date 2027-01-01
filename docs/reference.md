# Voyager Importer reference

<!-- prettier-ignore-start -->

Developer reference for `capell-app/voyager-importer`. Start with the [README](../README.md) for what the extension does and how to install it.

## Package Details

Voyager Importer is an **Available** Capell package in the **Capell Operations** product group. It ships as `capell-app/voyager-importer` and extends these surfaces: admin, console.

- Status: Available
- Tier: free
- Bundle: operations
- Composer package: `capell-app/voyager-importer`
- Namespace: `Capell\VoyagerImporter`
- Theme key: not applicable

## Technical Shape

### Service providers

- `Capell\VoyagerImporter\VoyagerImporterServiceProvider`
- `Capell\VoyagerImporter\Providers\ConsoleServiceProvider`

### Config files

- `packages/voyager-importer/config/voyager-importer.php`

### Models

- `ImportedRoleAssignment`
- `ImportedRolePermission`

### Extension contracts

- `VoyagerDeclarativeImportContributor`
- `VoyagerImportContributor`
- `VoyagerTableImportContributor`

### Actions

- `ApplyVoyagerResourceMetadataAction`
- `AssignVoyagerUserRolesAction`
- `AuthoriseVoyagerPlannedRecordsAction`
- `ConvertVoyagerSettingValueAction`
- `DeactivateImportedVoyagerUrlAction`
- `DetectVoyagerNavigationConflictsAction`
- `DetectVoyagerSchemaAction`
- `DetectVoyagerUnmappedColumnsAction`
- `DetectVoyagerUnmappedLocalesAction`
- `DetectVoyagerUrlConflictsAction`
- `DiscoverVoyagerMediaAction`
- `EnsureVoyagerUserEmailSafeAction`
- `ExecuteInPlaceVoyagerSettingsAction`
- `HasImportedVoyagerPageBeenEditedAction`
- `ImportVoyagerContributorTablesAction`
- `ImportVoyagerMediaAction`
- `ImportVoyagerMenusAction`
- `ImportVoyagerPageUrlAction`
- `ImportVoyagerPagesAction`
- `ImportVoyagerPostsAction`
- `ImportVoyagerRedirectsAction`
- `ImportVoyagerTranslationsAction`
- `InvalidateImportedVoyagerCachesAction`
- `InventoryVoyagerAction`
- `MapVoyagerColumnsAction`
- `PreviewVoyagerAction`
- `PublishCapturedResourceAction`
- `ReconcileLegacyVoyagerSourceKeysAction`
- `RecordSharedVoyagerUserReferencesAction`
- `RefuseLegacyVoyagerSourceKeysAction`
- `ResolveImportedVoyagerUsersAction`
- `ResolveInPlaceVoyagerSettingsTargetAction`
- `ResolveVoyagerAuthorAction`
- `ResolveVoyagerLayoutTargetsAction`
- `ResolveVoyagerPackageSkipsAction`
- `ResolveVoyagerSettingKeyAction`
- `ResolveVoyagerTemplateAction`
- `RewriteImportedVoyagerHtmlAction`
- `RewriteImportedVoyagerJsonAction`
- `RewriteVoyagerMediaUrlsAction`
- `RunDeclarativeVoyagerImportAction`
- `RunDedicatedVoyagerImportAction`
- `RunInPlaceVoyagerSettingsAction`
- `SaveImportedVoyagerTranslationAction`
- `WriteVoyagerPlannedRecordsAction`

### Data objects

- `SharedVoyagerUserReferencesData`
- `VoyagerImportCounts`
- `VoyagerImportOptions`
- `VoyagerMediaWrite`
- `VoyagerMenuItem`
- `VoyagerPageImportResult`
- `VoyagerPlannedRecord`
- `VoyagerSchema`
- `VoyagerTableImportDefinition`
- `VoyagerTranslationGroup`

### Command signatures

- `voyager-importer:import`
- `voyager-importer:inventory`
- `voyager-importer:make-resource`
- `voyager-importer:reconcile-legacy`

### Console command classes

- `ImportVoyagerCommand`
- `InventoryVoyagerCommand`
- `MakeVoyagerResourceCommand`
- `ReconcileLegacyVoyagerCommand`

### Manifest contributions

- `console-command: Capell\VoyagerImporter\Manifest\VoyagerImporterConsoleCommandContribution`

### Health checks

- `Capell\VoyagerImporter\Health\VoyagerImporterHealthCheck`


## Data Model

This package has no schema impact. It extends Capell through `console-command` contributions instead of declaring package-owned tables.

<!-- prettier-ignore-end -->
