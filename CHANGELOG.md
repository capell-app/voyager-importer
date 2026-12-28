# Changelog

## Unreleased

- The same import runs again after it was undone. A page or menu in the bin no longer holds its address or key, and the people, roles and settings that stayed are used again.
- The guide for an import into the same database names `site_domain_claim_locks` among the tables the writer needs for pages, posts and translations. An account set up by the earlier guide needs these rights too: without them the import stops before it writes anything and names them.
- On a site where changes wait for approval, new pages and posts come in unpublished, and those that visitors can see are left as they are and count as conflicts. The result says so.
- Imports work when Capell runs on MySQL. Each one was refused as "bound to a different database server", because MySQL gives stored keys back in its own order.
- Add schema inspection and migration previews for Voyager databases.
- Skip a user avatar the destination cannot store, import duplicate Voyager permission keys once, and treat only email-index violations as email conflicts.
- Report the underlying exception class and message when an execution fails.
- Route translated slugs at their own journalled URLs, import only the contributed tables matching the session scope, and give table converters a source-key resolver.
- Add `voyager-importer:reconcile-legacy` so a site blocked by legacy alias-based provenance can re-key it to a source label.
- Journal role assignments in the rollback report, purge rows a rollback created so a re-import works, and mark the target site's cached URLs stale after an import.
- Preview lists navigation key conflicts, and preview and execute agree when the selected source tables are empty.
- A translations-only rerun is no longer refused over the slugs of soft-deleted source rows, and a failing `user_roles` pair is labelled as `user_roles`.
