# Voyager Importer

<!-- prettier-ignore-start -->

Before Capell writes anything, you get a report of what your old Voyager database holds, from its content types and menus to the custom tables that will stay behind. Then you preview the import and, once it looks right, run it. A developer does this from the command line, with no screen in the admin.

Start with a restored copy of the Voyager database, meaning the old site's database loaded as a copy the import reads. Image and other files must already be copied onto the site's public storage folder. Posts need Blog installed and menus need Navigation.

Pages and media move as site content, and redirects and translations can come across too. User accounts with their roles move in a separate run. Voyager's settings stay behind. Password hashes are copied unchanged. Voyager's administrator and other privileged roles are refused unless you map them to a lower role. Custom tables, such as products or orders, stay behind unless a developer adds an importer for them. Each real run is recorded as a session you can roll back. Rollback leaves alone anything edited since the import, and the report lists changes you must undo by hand. Pages and posts arrive as drafts. With the publish option, rows that were published in Voyager are published in Capell too.

- **Price and availability:** Check current availability and price on the [Capell Marketplace listing](https://capell.app/marketplace/extensions/voyager-importer).
- **Licence:** Published under MIT in `composer.json`.
- **Requires:** `PHP ^8.4`, `capell-app/admin ^1.0`, `capell-app/core ^1.0.92`, `capell-app/migration-assistant ^1.0.63`, `illuminate/support ^11.0|^12.0|^13.0`, `spatie/laravel-package-tools ^1.15`, `spatie/laravel-permission ^5.0|^6.0|^8.0`, `spatie/laravel-settings ^3.0`.
- **Install:** `composer require capell-app/voyager-importer:@beta`.

## Quick Start

1. Install the package: `composer require capell-app/voyager-importer:@beta`.
2. Run `php artisan list voyager-importer` and confirm these commands are listed: `voyager-importer:import`, `voyager-importer:inventory`, `voyager-importer:make-resource`, `voyager-importer:reconcile-legacy`. Run any of them with `--help` to see its options.

## For Developers

A typed contributor contract provides a place to describe host-specific mappings.

## Configure

- **Configuration files:** `config/voyager-importer.php`.
- **Commands:** `php artisan voyager-importer:import`, `php artisan voyager-importer:inventory`, `php artisan voyager-importer:make-resource`, `php artisan voyager-importer:reconcile-legacy`.

## Limits And Pitfalls

- Install the required Capell packages at the versions in `composer.json`: `capell-app/admin ^1.0`, `capell-app/core ^1.0.92`, `capell-app/migration-assistant ^1.0.63`.

## Screens And Workflow

![Close-up of pages brought from Voyager](docs/screenshots/voyager-importer-close-up.webp)

![Pages created by the Voyager import, listed as drafts](docs/screenshots/voyager-imported-pages.png)

- Pages created by the Voyager import, listed as drafts (admin).
- Completed Voyager import session in Migration Assistant (admin).
- Close-up of pages brought from Voyager (admin).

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
| The inventory lists Capell tables instead of Voyager ones | No `--connection` was given, so the command read the application's own database and printed a warning | Look for the warning about `--connection` above the report | Add a database connection for the restored Voyager copy and run `php artisan voyager-importer:inventory --connection=<name>` |
| Posts or menus are counted as skipped | Blog stores posts and Navigation stores menus, and the needed package is not installed and enabled | Read `skipped_without_package` in the preview, or the warnings after the run | Install and enable Blog or Navigation, then run the import again |
| `voyager-importer:make-resource` is not listed | The resource generator writes application code, so it is only registered when `APP_ENV` is `local`, `dev`, `development` or `testing` | Run `php artisan env` on the machine where you ran `php artisan list voyager-importer` | Generate resources on a development machine and commit them, rather than on the live server |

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
