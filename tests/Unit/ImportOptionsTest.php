<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Data\VoyagerImportOptions;

it('validates persisted execution options and orders selected entities', function (): void {
    $options = VoyagerImportOptions::fromArray(['only' => ['settings', 'users']]);
    expect($options->only)->toBe(['users', 'settings'])
        ->and($options->toArray())->toBe(['only' => ['users', 'settings']]);
});

it('rejects invalid persisted execution options', function (): void {
    foreach ([null, [], ['only' => 'users'], ['only' => ['users', ['roles']]], ['only' => ['unknown']], ['only' => []]] as $options) {
        expect(fn () => VoyagerImportOptions::fromArray($options))->toThrow(InvalidArgumentException::class);
    }
});

it('retains locale mappings and publication choices in the session payload', function (): void {
    $payload = ['only' => ['translations', 'pages'], 'locale_map' => ['en_GB' => 'en', 'fr_FR' => 'fr'], 'publish_from_source_status' => true];
    $options = VoyagerImportOptions::fromArray($payload);
    expect($options->localeMap)->toBe(['en_GB' => 'en', 'fr_FR' => 'fr'])
        ->and($options->publishFromSourceStatus)->toBeTrue()
        ->and($options->toArray()['only'])->toBe(['pages', 'translations']);
    expect(fn () => VoyagerImportOptions::fromArray(['only' => ['pages'], 'locale_map' => ['en' => ['bad']]]))->toThrow(InvalidArgumentException::class);
});

it('retains the selected site and rejects invalid stored site IDs', function (): void {
    $options = VoyagerImportOptions::fromArray(['only' => ['pages'], 'site_id' => 42]);
    expect($options->siteId)->toBe(42)->and(data_get($options->toArray(), 'site_id'))->toBe(42);
    expect(fn () => VoyagerImportOptions::fromArray(['only' => ['pages'], 'site_id' => 0]))->toThrow(InvalidArgumentException::class);
});
