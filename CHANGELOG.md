# Changelog

## Unreleased

- Add schema inspection and migration previews for Voyager databases.
- Skip a user avatar the destination cannot store, import duplicate Voyager permission keys once, and treat only email-index violations as email conflicts.
- Report the underlying exception class and message when an execution fails.
- Route translated slugs at their own journalled URLs, import only the contributed tables matching the session scope, and give table converters a source-key resolver.
- Add `voyager-importer:reconcile-legacy` so a site blocked by legacy alias-based provenance can re-key it to a source label.
- Journal role assignments in the rollback report, purge rows a rollback created so a re-import works, and mark the target site's cached URLs stale after an import.
- Preview lists navigation key conflicts (including soft-deleted keys), and preview and execute agree when the selected source tables are empty.
- A translations-only rerun is no longer refused over the slugs of soft-deleted source rows, and a failing `user_roles` pair is labelled as `user_roles`.
