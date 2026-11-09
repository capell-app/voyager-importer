<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Actions\RewriteVoyagerMediaUrlsAction;

it('rewrites local storage URLs in HTML and nested JSON without changing unrelated URLs', function (): void {
    $action = app(RewriteVoyagerMediaUrlsAction::class);
    $map = ['gallery/photo.jpg' => '/media/12/photo.jpg'];
    expect($action->html('<img src="/storage/gallery/photo.jpg"><a href="https://example.test/storage/gallery/photo.jpg">Link</a>', $map))
        ->toBe('<img src="/media/12/photo.jpg"><a href="https://example.test/storage/gallery/photo.jpg">Link</a>');
    expect($action->json('[{"image":"gallery/photo.jpg"},{"nested":{"url":"/storage/gallery/photo.jpg"}}]', $map))
        ->toBe('[{"image":"/media/12/photo.jpg"},{"nested":{"url":"/media/12/photo.jpg"}}]');
});

it('rewrites mapped local media references in srcset, styles and data attributes', function (): void {
    $html = '<img srcset="/storage/a.png 1x, /storage/b.png 2x" data-src="/storage/a.png" style="background:url(/storage/b.png)">';
    expect(app(RewriteVoyagerMediaUrlsAction::class)->html($html, ['a.png' => '/media/a.png', 'b.png' => '/media/b.png']))
        ->toBe('<img srcset="/media/a.png 1x, /media/b.png 2x" data-src="/media/a.png" style="background:url(/media/b.png)">');
});

it('rewrites a known storage URL in any JSON field', function (): void {
    expect(app(RewriteVoyagerMediaUrlsAction::class)->json('{"background":"/storage/a.png"}', ['a.png' => '/media/a.png']))
        ->toBe('{"background":"/media/a.png"}')
        ->and(app(RewriteVoyagerMediaUrlsAction::class)->json('{"markup":"<img src=\"/storage/a.png\">"}', ['a.png' => '/media/a.png']))
        ->toBe('{"markup":"<img src=\"/media/a.png\">"}');
});
