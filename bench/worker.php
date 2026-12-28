<?php

declare(strict_types=1);

/* One process of the benchmark. It waits for the start, works, and prints the seconds since then. */

use App\Feed\FanOut;
use App\Feed\Publisher;
use App\Feed\Settings;
use App\Feed\StoredFeeds;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\ConfigurationUrlParser;

require __DIR__.'/../vendor/autoload.php';

[, $what, $stored, $author, $count] = $argv + ['', '', '400', '0', '0'];

$config = require __DIR__.'/../config/database.php';
$db = (new ConnectionFactory(new Container))->make((new ConfigurationUrlParser)->parseConfiguration($config['connections']['pgsql']), 'pgsql');
$settings = new Settings(celebrityFollowers: PHP_INT_MAX, stored: (int) $stored);
$fanOut = new FanOut($db, $settings, new StoredFeeds($db, $settings));
$publisher = new Publisher($db, $settings);

// The starting gun: run.php holds this lock until every process is waiting for it.
$db->select('SELECT pg_advisory_lock_shared(1), pg_advisory_unlock_shared(1)');
$start = hrtime(true);

match ($what) {
    'fan-out' => (function () use ($fanOut): void {
        while ($fanOut->work() !== null);
    })(),
    'publish' => array_map(fn (int $n): int => $publisher->publish((int) $author, "post {$n}"), range(1, (int) $count)),
    // The same rows without the lock that keeps ids in commit order.
    'publish-unordered' => array_map(fn (int $n): mixed => $db->transaction(function () use ($db, $author, $n): mixed {
        $db->scalar('SELECT followers FROM users WHERE id = ? FOR SHARE', [$author]);

        return $db->scalar('WITH post AS (INSERT INTO posts (author_id, body) VALUES (?, ?) RETURNING id),
            job AS (INSERT INTO fanout_jobs (post_id) SELECT id FROM post) SELECT id FROM post', [$author, "post {$n}"]);
    }), range(1, (int) $count)),
    default => throw new InvalidArgumentException($what),
};
echo (hrtime(true) - $start) / 1e9;
