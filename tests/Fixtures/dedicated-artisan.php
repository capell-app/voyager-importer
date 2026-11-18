<?php

declare(strict_types=1);

// A plain Laravel console entry for the dedicated-process tests. Testbench's own entry ignores configuration caches,
// so this one boots the ordinary framework bootstrap, which reads only the launcher's cache, with the providers the
// parent test registered.
use Illuminate\Foundation\Application;
use Symfony\Component\Console\Input\ArgvInput;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$path = getenv('APP_CONFIG_CACHE');
$configuration = is_string($path) && is_file($path) ? require $path : [];
$child = is_array($configuration) ? data_get($configuration, 'voyager-importer-testing.child') : null;
if (! is_array($child) || ! is_string($child['base_path'] ?? null) || ! is_array($child['providers'] ?? null)) {
    fwrite(STDERR, 'The dedicated test entry needs a launcher configuration cache.' . PHP_EOL);
    exit(2);
}

$app = Application::configure(basePath: $child['base_path'])->withProviders($child['providers'], withBootstrapProviders: false)->create();

exit($app->handleCommand(new ArgvInput));
