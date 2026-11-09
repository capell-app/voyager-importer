# Synthetic preview workbench

The package test creates an in-memory SQLite Voyager schema from the synthetic
`tests/Fixtures/1.8.0.json` fixture. It adds one synthetic page and runs the real
preview command against that connection. No customer data or Voyager classes are
used. The `prints a synthetic workbench preview` case in `tests/Unit/PreviewTest.php` runs the preview with the `voyager_fixture` connection, selecting settings and pages and requesting JSON.

The test checks exit code 0 and this decoded JSON result:

```json
{ "planned": { "settings": 1, "pages": 1 } }
```

The fixture includes one synthetic setting. The command is preview-only; no
source records are imported or changed.
