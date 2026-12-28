<?php

declare(strict_types=1);

/*
 * Starts everything the demo needs: PostgreSQL, the web server and a worker. Ctrl+C stops them again.
 * Set DB_URL to use a PostgreSQL server of your own instead of the local copy.
 */

use Local\LocalPostgres;
use Symfony\Component\Process\Process;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';

$port = (int) (getenv('PORT') ?: 8304);
$children = [];
$stopping = false;
$stop = function () use (&$stopping): void {
    $stopping = true;
};
if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler($stop);
} elseif (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, $stop);
    pcntl_signal(SIGTERM, $stop);
}

if (@fsockopen('127.0.0.1', $port, timeout: 1)) {
    fwrite(STDERR, "Port {$port} is already in use. Choose another one with the PORT environment variable.\n");
    exit(1);
}

$postgres = getenv('DB_URL') ? null : LocalPostgres::start('demo');
try {
    // Small numbers, so that the fan-out can be watched.
    $environment = ['APP_ENV' => 'local', 'LOG_CHANNEL' => 'stderr', 'FEED_CELEBRITY_FOLLOWERS' => '3000', 'FEED_BATCH' => '100'] + ($postgres ? ['DB_URL' => $postgres->url] : []);
    (new Process([PHP_BINARY, 'artisan', 'migrate', '--force'], env: $environment, timeout: 120))->mustRun();
    (new Process([PHP_BINARY, 'artisan', 'demo:seed'], env: $environment, timeout: 120))->mustRun();

    // Without OPcache, PHP compiles all of Laravel again for each request.
    $opcache = [...(extension_loaded('Zend OPcache') ? [] : ['-d', 'zend_extension=opcache']), '-d', 'opcache.enable_cli=1'];
    $children = [
        // Laravel's router script expects to run inside public/.
        'web' => new Process(
            [PHP_BINARY, ...$opcache, '-S', "127.0.0.1:{$port}", '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'],
            'public', $environment, timeout: null,
        ),
        'worker' => new Process([PHP_BINARY, 'artisan', 'demo:work'], env: $environment, timeout: null),
    ];
    $show = function (string $type, string $text): void {
        // The web server reports every request. Only show what is not routine.
        foreach (explode("\n", $text) as $line) {
            if (trim($line) !== '' && ! preg_match('/ (Accepted|Closing|\[2\d\d\]: .*|\[3\d\d\]: .*)$|Development Server|\[\w+\] URI: |^\s+\S+ .*~/', rtrim($line))) {
                fwrite(STDERR, $line."\n");
            }
        }
    };
    foreach ($children as $child) {
        $child->start($show);
    }

    echo "Feedline is running at http://127.0.0.1:{$port}\nPress Ctrl+C to stop.\n";
    while (! $stopping) {
        foreach ($children as $name => $child) {
            if ($name === 'worker' && ! $child->isRunning()) {
                echo "The worker is dead. Starting another one.\n";
                $children[$name] = $child->restart($show);
            } elseif (! $child->isRunning()) {
                throw new RuntimeException("The {$name} process stopped: ".$child->getErrorOutput());
            }
        }
        usleep(200_000);
    }
} finally {
    echo "Stopping...\n";
    array_map(fn (Process $child) => $child->stop(3), $children);
    $postgres?->stop();
}
