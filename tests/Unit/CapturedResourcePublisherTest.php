<?php

declare(strict_types=1);

use Capell\VoyagerImporter\Actions\PublishCapturedResourceAction;
use Capell\VoyagerImporter\Support\ResourcePublicationFilesystem;
use Illuminate\Support\Facades\File;

it('publishes captured files beneath the selected resource root without replacing existing files', function (): void {
    $directory = realpath(sys_get_temp_dir()) . '/voyager-publish-' . bin2hex(random_bytes(4));
    mkdir($directory, 0777, true);
    $root = $directory . '/CustomResources';
    $first = $root . '/Widgets/WidgetResource.php';
    $second = $root . '/Widgets/Schemas/WidgetForm.php';
    try {
        new PublishCapturedResourceAction(new ResourcePublicationFilesystem)->handle($root, [$first => 'resource bytes', $second => 'form bytes'], $second);
        expect(file_get_contents($first))->toBe('resource bytes')
            ->and(file_get_contents($second))->toBe('form bytes');

        expect(fn () => new PublishCapturedResourceAction(new ResourcePublicationFilesystem)->handle($root, [$first => 'replacement'], $first))
            ->toThrow(RuntimeException::class);
        expect(file_get_contents($first))->toBe('resource bytes');
    } finally {
        File::deleteDirectory($directory);
    }
});

it('rejects paths outside the selected root and symlinked descendants before writing', function (string $shape): void {
    $directory = realpath(sys_get_temp_dir()) . '/voyager-publish-' . bin2hex(random_bytes(4));
    $root = $directory . '/resources';
    $outside = $directory . '/outside';
    mkdir($root, 0777, true);
    mkdir($outside, 0777, true);
    $sentinel = $outside . '/existing.php';
    file_put_contents($sentinel, 'keep');
    $target = match ($shape) {
        'outside' => $outside . '/new.php',
        'traversal' => $root . '/../outside/new.php',
        'link' => $root . '/linked/new.php',
        default => throw new InvalidArgumentException('Unknown publication test shape.'),
    };
    if ($shape === 'link') {
        symlink($outside, $root . '/linked');
    }

    try {
        expect(fn () => new PublishCapturedResourceAction(new ResourcePublicationFilesystem)->handle($root, [$target => 'new'], $target))
            ->toThrow(RuntimeException::class);
        expect(file_get_contents($sentinel))->toBe('keep')
            ->and(file_exists($outside . '/new.php'))->toBeFalse();
    } finally {
        if (is_link($root . '/linked')) {
            unlink($root . '/linked');
        }

        File::deleteDirectory($directory);
    }
})->with(['outside', 'traversal', 'link']);

it('refuses a symlink in the selected resource root ancestry', function (): void {
    $directory = realpath(sys_get_temp_dir()) . '/voyager-publish-' . bin2hex(random_bytes(4));
    $outside = $directory . '/foreign';
    mkdir($outside . '/resources', 0777, true);
    file_put_contents($outside . '/resources/existing.php', 'keep');
    symlink($outside, $directory . '/linked');
    try {
        $root = $directory . '/linked/resources';
        expect(fn () => new PublishCapturedResourceAction(new ResourcePublicationFilesystem)->handle($root, [$root . '/new.php' => 'new'], $root . '/new.php'))
            ->toThrow(RuntimeException::class);
        expect(file_get_contents($outside . '/resources/existing.php'))->toBe('keep')
            ->and(file_exists($outside . '/resources/new.php'))->toBeFalse();
    } finally {
        unlink($directory . '/linked');
        File::deleteDirectory($directory);
    }
});

it('locks the resource root before creating its directories', function (): void {
    $directory = realpath(sys_get_temp_dir()) . '/voyager-publish-' . bin2hex(random_bytes(4));
    mkdir($directory, 0777, true);
    $root = $directory . '/resources';
    $lockPath = realpath('/tmp') . '/capell-voyager-resource-' . hash('sha256', $root) . '.lock';
    $lock = fopen($lockPath, 'c');
    assert(is_resource($lock));
    expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();
    try {
        expect(fn () => new PublishCapturedResourceAction(new ResourcePublicationFilesystem)->handle($root, [$root . '/Widget.php' => 'new'], $root . '/Widget.php'))
            ->toThrow(RuntimeException::class, 'lock');
        expect(file_exists($root))->toBeFalse();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
        File::deleteDirectory($directory);
    }
});

it('can acquire an existing read-only shared lock file', function (): void {
    $directory = realpath(sys_get_temp_dir()) . '/voyager-publish-' . bin2hex(random_bytes(4));
    mkdir($directory, 0777, true);
    $root = $directory . '/resources';
    $lockPath = realpath('/tmp') . '/capell-voyager-resource-' . hash('sha256', $root) . '.lock';
    file_put_contents($lockPath, '');
    chmod($lockPath, 0444);
    try {
        $target = $root . '/Widget.php';
        new PublishCapturedResourceAction(new ResourcePublicationFilesystem)->handle($root, [$target => 'resource'], $target);
        expect(file_get_contents($target))->toBe('resource');
    } finally {
        chmod($lockPath, 0644);
        File::deleteDirectory($directory);
    }
});

it('preserves a destination created after preflight', function (): void {
    $directory = realpath(sys_get_temp_dir()) . '/voyager-publish-' . bin2hex(random_bytes(4));
    mkdir($directory, 0777, true);
    $root = $directory . '/resources';
    $target = $root . '/Widgets/WidgetResource.php';
    $filesystem = new class extends ResourcePublicationFilesystem
    {
        public function publish(string $source, string $destination): bool
        {
            file_put_contents($destination, 'another writer');

            return parent::publish($source, $destination);
        }
    };
    try {
        expect(fn () => new PublishCapturedResourceAction($filesystem)->handle($root, [$target => 'captured'], $target))
            ->toThrow(RuntimeException::class);
        expect(file_get_contents($target))->toBe('another writer');
    } finally {
        File::deleteDirectory($directory);
    }
});

it('stages the complete resource and publishes its discoverable class last', function (): void {
    $directory = realpath(sys_get_temp_dir()) . '/voyager-publish-' . bin2hex(random_bytes(4));
    mkdir($directory, 0777, true);
    $root = $directory . '/resources';
    $resource = $root . '/Widgets/WidgetResource.php';
    $page = $root . '/Widgets/Pages/ListWidgets.php';
    $filesystem = new class($resource, $page) extends ResourcePublicationFilesystem
    {
        private int $links = 0;

        public function __construct(private readonly string $resource, private readonly string $page) {}

        public function publish(string $source, string $destination): bool
        {
            if (++$this->links === 1) {
                expect($destination)->toBe($this->page)
                    ->and(file_exists($this->resource))->toBeFalse()
                    ->and(glob(dirname($this->resource) . '/.voyager-resource-*'))->toHaveCount(1)
                    ->and(glob(dirname($this->page) . '/.voyager-resource-*'))->toHaveCount(1);

                return parent::publish($source, $destination);
            }

            expect($destination)->toBe($this->resource)
                ->and(file_get_contents($this->page))->toBe('page bytes');

            return false;
        }
    };
    try {
        expect(fn () => new PublishCapturedResourceAction($filesystem)->handle($root, [$resource => 'resource bytes', $page => 'page bytes'], $resource))
            ->toThrow(RuntimeException::class, 'Retained files require inspection');
        expect(file_exists($resource))->toBeFalse()
            ->and(file_get_contents($page))->toBe('page bytes');
    } finally {
        File::deleteDirectory($directory);
    }
});

it('refuses a capture that does not identify its resource class', function (): void {
    $directory = realpath(sys_get_temp_dir()) . '/voyager-publish-' . bin2hex(random_bytes(4));
    mkdir($directory, 0777, true);
    $root = $directory . '/resources';
    try {
        expect(fn () => new PublishCapturedResourceAction(new ResourcePublicationFilesystem)->handle($root, [$root . '/Page.php' => 'page'], $root . '/MissingResource.php'))
            ->toThrow(RuntimeException::class, 'resource class is missing');
        expect(file_exists($root))->toBeFalse();
    } finally {
        File::deleteDirectory($directory);
    }
});

it('does not activate a resource if a published dependency changes', function (string $change): void {
    $directory = realpath(sys_get_temp_dir()) . '/voyager-publish-' . bin2hex(random_bytes(4));
    mkdir($directory, 0777, true);
    $root = $directory . '/resources';
    $resource = $root . '/Widgets/WidgetResource.php';
    $page = $root . '/Widgets/Pages/ListWidgets.php';
    $filesystem = new class($change) extends ResourcePublicationFilesystem
    {
        private int $links = 0;

        public function __construct(private readonly string $change) {}

        public function publish(string $source, string $destination): bool
        {
            $result = parent::publish($source, $destination);
            if (++$this->links === 1 && $result) {
                unlink($destination);
                if ($this->change === 'replace') {
                    file_put_contents($destination, 'another writer');
                }
            }

            return $result;
        }
    };
    try {
        expect(fn () => new PublishCapturedResourceAction($filesystem)->handle($root, [$resource => 'resource bytes', $page => 'page bytes'], $resource))
            ->toThrow(RuntimeException::class, 'dependency changed');
        expect(file_exists($resource))->toBeFalse()
            ->and(file_exists($page))->toBe($change === 'replace');
        if ($change === 'replace') {
            expect(file_get_contents($page))->toBe('another writer');
        }
    } finally {
        File::deleteDirectory($directory);
    }
})->with(['delete', 'replace']);

it('reports already published output when a later no-clobber publication fails', function (): void {
    $directory = realpath(sys_get_temp_dir()) . '/voyager-publish-' . bin2hex(random_bytes(4));
    mkdir($directory, 0777, true);
    $root = $directory . '/resources';
    $first = $root . '/Widgets/WidgetResource.php';
    $second = $root . '/Widgets/Schemas/WidgetForm.php';
    $filesystem = new class extends ResourcePublicationFilesystem
    {
        private int $links = 0;

        public function publish(string $source, string $destination): bool
        {
            return ++$this->links === 2 ? false : parent::publish($source, $destination);
        }
    };
    try {
        expect(fn () => new PublishCapturedResourceAction($filesystem)->handle($root, [$first => 'resource bytes', $second => 'form bytes'], $second))
            ->toThrow(RuntimeException::class, 'Retained files require inspection');
        expect(file_get_contents($first))->toBe('resource bytes')
            ->and(file_exists($second))->toBeFalse();
    } finally {
        File::deleteDirectory($directory);
    }
});

it('retains output changed by another writer when a later publication fails', function (string $change): void {
    $directory = realpath(sys_get_temp_dir()) . '/voyager-publish-' . bin2hex(random_bytes(4));
    mkdir($directory, 0777, true);
    $root = $directory . '/resources';
    $first = $root . '/Widgets/WidgetResource.php';
    $second = $root . '/Widgets/Schemas/WidgetForm.php';
    $filesystem = new class($first, $change) extends ResourcePublicationFilesystem
    {
        private int $links = 0;

        public function __construct(private readonly string $first, private readonly string $change) {}

        public function publish(string $source, string $destination): bool
        {
            if (++$this->links === 1) {
                return parent::publish($source, $destination);
            }

            if ($this->change === 'replace') {
                unlink($this->first);
            }

            file_put_contents($this->first, 'another writer');

            return false;
        }
    };
    try {
        expect(fn () => new PublishCapturedResourceAction($filesystem)->handle($root, [$first => 'resource bytes', $second => 'form bytes'], $second))
            ->toThrow(RuntimeException::class, 'Retained files require inspection');
        expect(file_get_contents($first))->toBe('another writer')
            ->and(file_exists($second))->toBeFalse();
    } finally {
        File::deleteDirectory($directory);
    }
})->with(['edit', 'replace']);
