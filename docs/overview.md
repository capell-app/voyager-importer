# Voyager Importer

<!-- prettier-ignore-start -->

Before Capell writes anything, you get a report of what your old Voyager database holds, from its content types and menus to the custom tables that will stay behind. Then you preview the import and, once it looks right, run it. A developer does this from the command line, with no screen in the admin.

Start with a restored copy of the Voyager database, meaning the old site's database loaded as a copy the import reads. Image and other files must already be copied onto the site's public storage folder. Posts need Blog installed and menus need Navigation.

Pages and media move as site content, and redirects and translations can come across too. User accounts with their roles move in a separate run. Voyager's settings stay behind. Password hashes are copied unchanged. Voyager's administrator and other privileged roles are refused unless you map them to a lower role. Custom tables, such as products or orders, stay behind unless a developer adds an importer for them. Each real run is recorded as a session you can roll back. Rollback leaves alone anything edited since the import, and the report lists changes you must undo by hand. Pages and posts arrive as drafts. With the publish option, rows that were published in Voyager are published in Capell too.

# Overview

Voyager Importer inspects Voyager tables on a Laravel database connection without loading Voyager. It produces source inventory and planned counts, and can execute supported source shapes through Migration Assistant. Review the admin guide for current restrictions.

---

For how to use Voyager Importer, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
