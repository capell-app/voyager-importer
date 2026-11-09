# Voyager Importer

<!-- prettier-ignore-start -->

## What It Does

Voyager Importer inspects a Voyager database, previews migration counts without loading Voyager classes, and runs guarded imports of supported content that can be rolled back.

- **Price and availability:** Check current availability and price on the [Capell Marketplace listing](https://capell.app/extensions/voyager-importer).
- **Licence:** Published under MIT in `composer.json`.
- **Requires:** `PHP ^8.4`, `capell-app/admin ^1.0`, `capell-app/core ^1.0.75`, `capell-app/migration-assistant ^1.0.51`, `illuminate/support ^11.0|^12.0|^13.0`, `spatie/laravel-package-tools ^1.15`, `spatie/laravel-permission ^5.0|^6.0|^8.0`, `spatie/laravel-settings ^3.0`.
- **Install:** `composer require capell-app/voyager-importer`.

Operators review an inventory and a preview, then run `voyager-importer:import --execute` after a confirmation; each execution is a recorded session that can be rolled back.

## Who It Is For

**For developers:** A typed contributor contract provides a place to describe host-specific mappings.

**For teams:** A preview shows migration teams the source counts before any import is attempted, and an executed import can be rolled back.

## Quick Start

1. Install the package: `composer require capell-app/voyager-importer`.
2. See it working: run `php artisan voyager-importer:inventory`.
3. Run `php artisan list voyager-importer` and confirm these commands are listed: `voyager-importer:import`, `voyager-importer:inventory`, `voyager-importer:make-resource`, `voyager-importer:reconcile-legacy`. Run any of them with `--help` to see its options.

## Configure

- **Configuration files:** `config/voyager-importer.php`.
- **Commands:** `php artisan voyager-importer:import`, `php artisan voyager-importer:inventory`, `php artisan voyager-importer:make-resource`, `php artisan voyager-importer:reconcile-legacy`.

## Limits And Pitfalls

- Install the required Capell packages at the versions in `composer.json`: `capell-app/admin ^1.0`, `capell-app/core ^1.0.75`, `capell-app/migration-assistant ^1.0.51`.

## Screens And Workflow

![Voyager Importer extension preview image](docs/assets/marketplace/extension-card.jpg)

- Voyager Importer extension preview for Marketplace cards.

## Install Impact

- Required packages: `capell-app/admin`, `capell-app/core`, `capell-app/migration-assistant`.
- Admin navigation: no admin page or resource contribution is declared.
- Admin/editor extensions: none declared.
- Permissions: no package permission declarations or Shield gates detected; host access rules still apply.
- Public routes: none declared.
- Database changes: no package migrations declared.
- Config: `config/voyager-importer.php`.
- Settings: no package settings declared.
- Queues or schedules: none declared.
- Cache tags: none declared.
- Commands: `voyager-importer:import`, `voyager-importer:inventory`, `voyager-importer:make-resource`, `voyager-importer:reconcile-legacy`.

## Troubleshooting

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| Package surface is missing after install | Provider or manifest is not loaded | Confirm `capell.json`, package `composer.json`, and provider registration | Reinstall the package, refresh Composer autoload, and clear host caches |
| Execution refuses the source label or reports a changed server | The label is unknown, or it is bound to a different database server | Compare the label and connection with those used for the earlier session | Reuse the original label; if the source has genuinely moved rerun with `--repoint-source`, or use `--new-source` to bind a server registered to another label |
| Duplicate permission keys appear as skipped | Voyager permissions rows repeat a key | Read the skipped count in the session result | No action is needed; each key is imported once and repeats are counted as skipped duplicates |
| A column such as avatar is reported as unmapped | The destination table has no such column | Check the destination users table | Add the column, or rerun with `--skip-unmapped` to record the skipped field names |
| Execution fails | A source row or destination write was rejected | Read the `Cause:` line, which names the exception class and, for a database error, its SQLSTATE and driver code without row values | Fix the cause, then resume with `--session=<uuid>` and the same `--connection` and `--source-label` |

## Upgrading

No manual steps between minor versions.

Read [CHANGELOG.md](CHANGELOG.md) before upgrading.

## Next Steps

- [Package docs](docs/README.md)
- [Overview](docs/overview.md)
- [Worked extension examples](docs/extension-contracts.md)
- [Admin guide](docs/admin-guide.md)
- Configuration files: [`config/voyager-importer.php`](config/voyager-importer.php).
- [Troubleshooting](#troubleshooting)
- [Developer reference](docs/reference.md)
- [Marketplace assets](docs/assets/marketplace/)
- [Capell content language plan](../../docs/CONTENT_LANGUAGE_PLAN.md)
- [Capell documentation design system](../../docs/DESIGN_SYSTEM.md)
- [Capell and package ERD notes](../../docs/erd/capell-and-package-erds.md)
- Related packages: [Migration Assistant](../migration-assistant/README.md), [Blog](../blog/README.md), [HTML Cache](../html-cache/README.md), [Navigation](../navigation/README.md).

<!-- prettier-ignore-end -->
