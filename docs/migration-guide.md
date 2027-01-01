# Migrating from Voyager

Voyager's repository is archived on GitHub and its last release was 1.8.0 in September 2024, so the site you are moving off no longer receives fixes. Plan the move rather than wait for an update.

This is the runbook for moving a Voyager site into Capell. It covers one site, from the first inventory to the rollback decision. The [admin guide](admin-guide.md) is the option reference; this guide is the order to do things in.

Voyager Importer reads Voyager's tables directly over a Laravel database connection. It never loads Voyager classes, so it works on a Laravel version Voyager cannot run on. Execution runs inside Migration Assistant, which records a session, a result report and a rollback report.

## Prerequisites

- A Capell 4 application with `capell-app/migration-assistant` and `capell-app/voyager-importer` installed, and Migration Assistant's migrations applied.
- Enable Blog and Navigation when importing posts and menus respectively. Without them, those entities are skipped.
- A site in Capell to receive pages and posts, and its numeric ID (`--site-id`).
- A Capell language for each Voyager translation locale you import, with the source-to-language mapping for `--locale-map`.
- The theme's layout and blueprint keys for pages and articles, if they are not the site's defaults.
- A restored scratch copy of the Voyager database. The standard workflow uses its own named Laravel connection with a read-only user; the experimental same-database settings path requires the restricted profiles described below.
- The source site's public files, on the local `public` disk of the application that runs the import.
- Your Capell user's ID, for `--actor-id`. Rollback needs an actor that holds `import-session.rollback`; see [Rollback](#rollback).

## Table naming and collisions

The importer reads Voyager tables from the source connection and writes only to Capell's own tables. It does not rename or alter either side.

- If your application already has tables with the same names as Capell's (for example `widgets` or `notes`), resolve that when you install Capell, before the first import. Nothing in the importer works around a collision.
- Custom tables, such as products or orders, are not imported. Inventory lists them as `custom_tables` so you can plan for them. They stay where they are, and your application keeps using them.

## In place or through a connection

Rehearse against a restored scratch copy. For the standard separate-database workflow:

1. Restore the Voyager database dump into a scratch database.
2. Add a Laravel connection for it in `config/database.php`, such as `voyager`.
3. Pass that name as `--connection`.

The standard workflow refuses Laravel's default connection and aliases of the destination database. Keep the restored source copy unchanged, for example by restricting writes to it. The explicit [`--in-place` settings path](#experimental-import-into-the-same-physical-database) instead reads the logical default or named source through a dedicated reader and writes through a restricted destination profile. That explicit-profile path supports settings on MariaDB 10.11 and 11.8. The dedicated-process arrangement below also provides read-only shared-user references and the existing built-in site import sequence.

Choose one short, stable source label for the whole migration, such as `customer-a-2026`, and use it for every preview, execution and resume.

## Before you start: freeze and back up

1. Take a full dump of the Capell database and a snapshot of its storage. This is your rollback point for anything outside the import session.
2. Freeze content changes on the Voyager site for the final run (maintenance mode, or an editor freeze). A rehearsal on an older dump needs no freeze.
3. Rehearse first on a staging copy of Capell. Run the whole sequence twice: the second run should report no created or updated rows.

## Run the migration

### 1. Inventory

```bash
php artisan voyager-importer:inventory --connection=voyager --json
```

Inventory lists which optional Voyager columns and tables exist (the schema shape), BREADs with their relationship rows, setting keys (never values), menus, custom tables and anything unsupported. It writes nothing.

### 2. Preview

```bash
php artisan voyager-importer:import --connection=voyager --source-label=customer-a-2026 --only=users,roles,settings,media,pages,posts,translations,menus,redirects --site-id=1 --post-url-prefix=/articles --json
```

Add `--source-url=https://www.example.com`, with the address of the old site, to the preview and to the site execution. Voyager's editor stores pictures in a text under that full address, and only this option tells the import that they are the site's own.

Preview is the default. It reports planned counts per entity and lists:

- `missing_prerequisites`, if a layout or blueprint key does not exist on the target site (pass `--page-layout`, `--page-blueprint`, `--article-layout` or `--article-blueprint`);
- destination URL conflicts (resolve them, or pass `--url-conflict=skip` to import those rows without the URL);
- source roles that need a non-privileged mapping with `--role-map`;
- `unmapped_columns`: page and post columns with content the importer does not map, such as Voyager's standard `meta_keywords` and `image`. Search title, search description and `excerpt` come along: a page's from `meta_title` and `meta_description`, a post's from `seo_title` and `meta_description`. Execution refuses on these. Map them with a contributor (see the [extension contracts](extension-contracts.md)), or pass `--skip-unmapped` to preview and site execution to import the rows and record the skipped field names in the session result;
- `unmapped_locales`: source translation locales that site execution cannot place. Every page or post translation locale needs a `--locale-map` entry, even when the code is unchanged (`fr=fr`), and the destination needs that language. Add missing languages in Capell before the site execution;
- `navigation_conflicts`: source menus whose key the destination site already uses. A fresh Capell install has its own `main` navigation, so a Voyager `main` menu conflicts until you rename or delete the destination navigation. A navigation in the bin does not count.

Global entities (users, roles and settings) and site-owned entities (pages, posts, translations, media, menus and redirects) cannot currently be selected in the same execution. The preview can inspect both; run separate executions in dependency order. When source locales need mapping, pass it to both preview and site execution, for example `--locale-map=fr_FR=fr`.

### 3. Execute

```bash
php artisan voyager-importer:import --connection=voyager --source-label=customer-a-2026 --only=users,roles,settings --actor-id=1 --role-map=admin=voyager-admin --execute --json
php artisan voyager-importer:import --connection=voyager --source-label=customer-a-2026 --only=media,pages,posts,translations,menus,redirects --site-id=1 --post-url-prefix=/articles --actor-id=1 --execute --json
```

Execution needs `--execute`, `--only`, `--source-label` and interactive confirmation. Add `--force` for unattended runs and for the `production`, `prod` and `live` environments. Imported pages and posts are drafts unless you pass `--publish-from-source-status`.

The import stops at the first file it cannot bring: a document such as a PDF, an SVG picture, a file over the size limit or one that is gone. Pass `--skip-unmapped` to leave such files out and have each named in the result. The page keeps the old address, which works while the file stays in the public storage folder.

If a run fails, read the `Cause:` line and fix the cause. If a session was created, find it in Migration Assistant and set `SESSION_ID` to its UUID before resuming it:

```bash
php artisan voyager-importer:import --connection=voyager --source-label=customer-a-2026 --session="${SESSION_ID:?Set SESSION_ID to the session UUID}" --execute
```

If the command was refused before a session was created, correct the cause and rerun the original command.

### 4. Re-run to prove it is stable

Run the same execution again. An unchanged source reports no created or updated rows, only skipped ones.

Words that somebody changed in Capell since the first run stay as they are. The result names each of these pages under `unmapped_fields`, and the rest of the import goes on.

### 5. Custom Voyager BREADs

For a BREAD your application owns, first create its application model and destination table. Generate a Filament resource using the destination model, then apply BREAD metadata from the restored Voyager connection:

```bash
php artisan voyager-importer:make-resource products --connection=voyager
```

The BREAD must name an existing `App\Models` class. Filament generates from that model and its database connection; the connection option selects only the Voyager metadata. If Filament would resolve the name to a different model, the maker refuses to publish; create the resource manually or rename the model. Run this on staging or with admin access controlled while you review: a panel can discover the resource as soon as its files are published. Voyager core BREADs are refused. Importing a custom table's rows needs a contributor; see the [extension contracts](extension-contracts.md).

The maker refuses existing target files and symbolic-link directories. If publication stops after some files were created, it reports the paths that need inspection; reconcile those files before retrying. A crash may leave staged or partially published files, so check the chosen resource directory before another attempt.

## Worked inventory example

A synthetic inventory (abridged) for a small site:

```json
{
    "schema": { "settingsGroup": true, "userRoles": true },
    "breads": [{ "name": "pages", "rows": 18, "relationships": 0 }],
    "settings": [{ "key": "site.title", "group": "Site", "type": "text" }],
    "menus": [
        { "name": "main", "items": 12 },
        { "name": "admin", "items": 9 }
    ],
    "custom_tables": ["orders", "products"],
    "unsupported": [
        {
            "item": "orders",
            "reason": "Custom tables require a host contributor."
        },
        { "item": "admin", "reason": "Voyager admin menus are not imported." },
        {
            "item": "execution",
            "reason": "The selected entities cannot be imported."
        }
    ]
}
```

How to read it:

- `custom_tables` are yours to handle. Capell does not touch `orders` or `products`.
- The `admin` menu is excluded. Only `main` is a candidate for the `menus` entity.
- The `execution` row is a standing reminder that execution covers only the supported entities, not the whole site.
- Setting keys that look like secrets are shown as `[redacted]`, and values are never read.

## Verify

1. Open the import session in Migration Assistant and compare created, updated, skipped and conflicting counts with the preview.
2. Spot-check pages, posts, menus, redirects and media in the admin. Every imported URL should resolve.
3. Open a sample of old public URLs and confirm they either render or redirect.
4. Check that imported users can reset their passwords and that imported roles carry the permissions you expect. Permissions are not copied wholesale.

## Rollback

Rollback runs from Migration Assistant's artisan commands against the signed rollback report stored with the import session. It needs an authorised actor: an active user who holds the `import-session.rollback` permission, directly or through a role. A global session also needs a global administrator. Capell's permission sync grants every Migration Assistant permission, including this one, to `super_admin`, so a super admin can roll back without setup. Any other role needs the permission granted before the import, or rollback is rejected as unauthorised. If a super admin is refused, run `php artisan capell:admin-sync-permissions` to grant it. Where Capell Admin registers a policy for a record type, such as roles, users and pages, the actor also needs that type's update and delete permissions. If those permissions are missing, for example the role permissions on a fresh install, run `php artisan capell:admin-sync-permissions` to create them. Records without a policy, such as settings, permissions and translations, are covered by the rollback permission and the administrator or site checks above. The global and site executions create separate sessions: review and roll them back in reverse execution order. Set `SESSION_ID` to the import session ID or UUID and `ACTOR_ID` to the authorised user ID before running these commands for each session.

```bash
php artisan migration-assistant:rollback-report "${SESSION_ID:?Set SESSION_ID to the import session}"
php artisan migration-assistant:rollback-execute "${SESSION_ID:?Set SESSION_ID to the import session}" --actor="${ACTOR_ID:?Set ACTOR_ID to the authorised user ID}" --dry-run
php artisan migration-assistant:rollback-execute "${SESSION_ID:?Set SESSION_ID to the import session}" --actor="${ACTOR_ID:?Set ACTOR_ID to the authorised user ID}"
```

The report lists each recorded change: the record type, its ID, its site (or global) and whether the import created or updated it. Read the report first, then dry-run it, and only then execute it. The last command says how many pages go to the bin and how many stay, and asks first; a script adds `--force`. Review the results: pages somebody changed or uses stay and are named, and the others are in the bin. Imported people, roles, settings and other records without a bin stay, and the command lists them by number and kind; the same import uses them again. The rollback never removes a role assignment the import made either, because one granted again by hand looks the same. It lists each one it keeps under the manual instructions, with any that give admin access first, and exits with code 3 while anything remains, so remove the ones that should go, such as an imported administrator role, before you treat the rollback as finished.

- Roll back a session before anyone edits the imported content. After that, restore the database dump from the freeze step instead.
- Decide the rollback point and its time limit before the final run, and write it down.

## What is not imported

- Custom tables and their rows, unless you write a contributor. Orders, products and similar data stay in place.
- The site's name, description and logo. Voyager keeps them as settings such as `site.title`. The import stores those rows under the same names for your own code, and nothing in Capell reads them. Enter the name and logo on the site in Capell.
- Voyager's admin menu, permission groups and category relationships.
- Voyager's own screens and BREAD definitions, other than as input to `voyager-importer:make-resource`.
- Setting values read by inventory (inventory reports keys only; settings are imported in execution).
- Page images, unless mapped or explicitly skipped with `--skip-unmapped`. Source files must be on the local `public` disk; media replacement is refused.
- Translated fields other than the title, text and slug, which fail the import unless `--skip-unmapped` is passed. Unmapped locales always fail it.
- Activity-log entries and host translation-save listeners for quietly saved users and translations.

## Troubleshooting

| What you see                                     | What it means                                                 | What to do                                                                                                                                                           |
| ------------------------------------------------ | ------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| The label is unknown, or the server has changed  | A label is bound to the database server behind the connection | Reuse the original label. If the source has genuinely moved, rerun with `--repoint-source`; to bind a server already registered to another label, use `--new-source` |
| `Nothing was written` with missing prerequisites | The target site lacks a layout or blueprint the import needs  | Create it, or pass `--page-layout`, `--page-blueprint`, `--article-layout` or `--article-blueprint`                                                                  |
| `Nothing was written` with URL conflicts         | Source rows have URLs that already exist on the site          | Rename or remove the destination pages, or pass `--url-conflict=skip`                                                                                                |
| Roles are refused                                | A source role matches a privileged Capell role                | Map it to a non-privileged target with `--role-map`                                                                                                                  |
| A field such as `avatar` is unmapped             | The destination table has no such column                      | Add the column, or pass `--skip-unmapped`                                                                                                                            |
| Execution fails                                  | A source row or destination write was rejected                | Read the `Cause:` line, fix it, then resume with `--session=<uuid>`                                                                                                  |
| The import process was killed mid-run            | The database rolled back, but copied media files stayed       | Run the same import again. It first removes media files that the killed run created and never committed, using the journal in `storage/framework/voyager-importer`   |
| Legacy provenance stops execution                | Earlier alias-based keys cannot prove their source            | Do not reuse the mappings for another source; see the admin guide                                                                                                    |

## Experimental import into the same physical database

The explicit-profile `--in-place` path supports **settings only on MariaDB 10.11 and 11.8**. Every other server, including other MariaDB series and MySQL, is refused. The write plan records the series, so a server upgraded between preview and execution or rollback changes the plan and is refused.
The `--dedicated` arrangement runs shared-user references and built-in site
imports in a child process whose default is the restricted writer; see below. Role pivots and
contributor callbacks remain unsupported for in-place execution.

Configure `voyager-importer.in_place.reader_connection` and
`voyager-importer.in_place.writer_connection` as distinct connection profiles.
The reader needs SELECT-only table grants. Give it SELECT on every Capell table: undoing an
import reads who else uses a page or picture, and leaves in place, by name, what it cannot check. The writer needs table-level DML only
on the actual settings destination and Migration Assistant storage, with SELECT
on required host parent tables. An import of pages, posts or translations also
writes to Core's `site_domain_claim_locks`: give the writer SELECT, INSERT, UPDATE
and DELETE on it, with your Capell table prefix in front, and leave these rights
out for every other import. The reader needs SELECT on it too. Without them the import stops before it writes
anything and names what is missing. An import of pages made with an earlier
version can be undone once the writer has these rights. Neither account may have global/schema grants,
roles, PUBLIC grants, grant options, routine/proxy privileges or DDL privileges.
The reader also needs SELECT on `mysql.procs_priv`, `mysql.proxies_priv`,
`mysql.roles_mapping` and `mysql.func`; registered native UDFs prevent execution.
The profiles must use fresh, nonpersistent PDO connections without read/write
splitting. Use matching explicit TCP endpoints and database names; socket and URL
DSNs are not supported. Resolved connection names must match their configuration
keys. Do not copy an internal `name` from an existing resolved connection. A scoped
advisory-lock challenge proves that the actual PDO sessions share one server and
releases only its own lock before continuing. Configure external settings and permission tables through their own
repository/package configuration; a Core prefix does not rename them.

The logical source may be the default connection or `--connection`. This profile
is used only for metadata inspection and requires global SELECT visibility to
prove that no incoming cross-schema cascade is hidden. All source rows are read
through the restricted reader. All import/provenance/rollback writes use the
restricted writer. The default connection and its transaction state are retained.

Preview with `voyager-importer:import --in-place --only=settings
--source-label=legacy --json`. It writes no session and returns a physical
`write_plan` plus `write_plan_digest`. Execute with the same options,
`--execute --force` and `--write-plan-digest=<digest-from-preview>`. The digest
binds schema, physical model/storage tables, connection identities, effective
privileges and database topology. Raw account/grant records and credentials are
not included in the plan. A changed plan is refused before session or data writes.
Persisted sessions resume with `--in-place --session=<uuid> --source-label=legacy
--execute --force`; their original plan is revalidated.

Destination triggers and cascades into protected tables are refused. Ordinary
foreign keys from destination child rows to read-only host users remain allowed.
Rollback uses the signed original physical plan, and refuses alias, privilege,
schema or topology changes. This capability is a bounded local migration path;
complete Voyager in-place support and production-engine readiness require the
remaining entity/contributor and deployment-specific evidence.

### Dedicated restricted CLI process

**Experimental: settings, shared-user references and pages have been verified in an installed application on MariaDB 10.11.19, and the in-place MariaDB suite also passes on 11.8.10, including unchanged reruns and protected-source comparisons. Other entity groups still need their receiving-application checks. Page checks used explicit reporting for unsupported custom fields; this does not establish complete site parity.**

Run these imports with `--in-place --dedicated` from the ordinary application.
The command does not import anything itself: it writes a private configuration
cache (mode 0600, in a 0700 directory under `storage/framework`) holding the
application's configuration with only the three restricted profiles named by
`voyager-importer.in_place.inspector_connection`, `reader_connection` and
`writer_connection`, the writer as the default connection, a synchronous queue
and `array` cache and session stores. Administrative and other application
connections and Redis credentials are left out. It then starts
`artisan voyager-importer:import --in-place --in-place-process` as a child with
no inherited environment variables, so the child boots from that cache alone and
its default is the restricted writer before any provider runs. The child's
output and exit code are passed through, and the cache is removed when the child
exits, including after a failure. Set `migration-assistant.dedicated_process.entry`
only if Artisan is not at `base_path('artisan')`.

All three profiles must be MariaDB connections without a URL. The inspector must
be SELECT-only with complete global visibility. The reader and writer retain the
table-grant restrictions above. The child refuses to run unless it booted from
the launcher's cache, its default is the writer, its configuration holds exactly
the three profiles and its environment carries no other database credential,
database URL or root password. It keeps that arrangement through termination and
never switches the default at runtime. Running `--in-place-process` directly is
refused for the same reasons.

Roll back a dedicated import with
`php artisan migration-assistant:rollback-execute <session> --actor=<id> --dedicated`.
The rollback runs in the same kind of child, limited to the profiles the import
recorded in its rollback report. One child shows what would go, the command asks, and a
second child does it. With `--force` there is no question.

Preview and execute use the same flags and explicit digest as above, adding
`--dedicated`. Import `--only=users` separately with the same source label
when content needs author references: this records existing primary keys only,
without creating, changing or deleting a user, copying passwords, or claiming
rollback ownership of host identities. Linked references have separate counts.
Settings remain a global import. Built-in site entities (`pages`, `posts`,
`translations`, `menus`, `redirects`, `media`) require `--site-id` and separate
sessions from global imports. Each group's actual model tables, content graph
edges and enabled HTML-cache stale queue must fit its physical plan and exact
writer grants. Graph/cache finalisation occurs within the guarded transaction,
including derived graph rebuilding during rollback. Role pivots and contributor
callbacks are refused. Validate this arrangement against the installed application
and its source/destination invariants before using it for a migration.
