<?php

declare(strict_types=1);

/*
 * Measures reads, fan-out, one celebrity post and publishing against a real PostgreSQL. Takes about five minutes.
 *
 *   php bench/run.php
 */

use App\Demo\PlainFeed;
use App\Feed\Following;
use App\Feed\HomeFeed;
use App\Feed\Publisher;
use App\Feed\Settings;
use App\Feed\StoredFeeds;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Local\LocalPostgres;
use Symfony\Component\Process\Process;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';

const AUTHORS = 500;
const POSTS_EACH = 40;
const CELEBRITIES = 10; // how many of a reader's authors are celebrities
const READS = 300;
const FANS = 20_000;
const ROUNDS = 5;

$postgres = getenv('DB_URL') ? null : LocalPostgres::start('bench');
$schema = 'bench_'.bin2hex(random_bytes(4));
$environment = ['DB_SCHEMA' => $schema, 'DB_LOCK_TIMEOUT' => '120s', 'DB_IDLE_TRANSACTION_TIMEOUT' => '120s'] + ($postgres ? ['DB_URL' => $postgres->url] : []);
foreach ($environment as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();

/** @param  non-empty-list<float>  $values */
function quantile(array $values, float $q): float
{
    sort($values);

    return $values[(int) (count($values) * $q)];
}

/**
 * Starts the processes, waits until all are ready, and lets them go.
 *
 * @param  list<list<string>>  $arguments  for each process
 * @return float seconds until the last one was done
 */
function race(array $arguments): float
{
    DB::select('SELECT pg_advisory_lock(1)');
    $workers = array_map(fn (array $args): Process => new Process([PHP_BINARY, 'bench/worker.php', ...$args], timeout: 600), $arguments);
    array_map(fn (Process $worker) => $worker->start(), $workers);
    do {
        usleep(20_000);
        foreach ($workers as $worker) {
            $worker->isRunning() || throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
        }
        $waiting = DB::scalar("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND NOT granted");
    } while ($waiting < count($workers));
    DB::select('SELECT pg_advisory_unlock(1)');

    return max(0.0, ...array_map(function (Process $worker): float {
        $worker->wait() === 0 || throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());

        return (float) $worker->getOutput();
    }, $workers));
}

/** @return list<string> */
function fanOut(int $stored): array
{
    return ['fan-out', (string) $stored];
}

try {
    $db->statement("CREATE SCHEMA {$schema}");
    Artisan::call('migrate', ['--force' => true]);
    $home = new HomeFeed($db);
    $plain = new PlainFeed($db);
    $settings = new Settings;
    $stored = new StoredFeeds($db, $settings);
    $following = new Following($db, $stored);

    echo $db->scalar('SELECT version()'), "\n\n";

    // Authors 1 to 500, of which every 50th is a celebrity, and three readers who follow 50, 200 and all 500 of them.
    $db->unprepared("
        INSERT INTO users (name) SELECT 'author ' || n FROM generate_series(1, ".AUTHORS.") n;
        INSERT INTO users (name) SELECT 'reader ' || n FROM generate_series(1, 3) n;
        INSERT INTO feeds (user_id) SELECT id FROM users ORDER BY id;
        INSERT INTO posts (author_id, body, pushed) SELECT a, repeat('x', 100), true
        FROM generate_series(1, ".POSTS_EACH.') n CROSS JOIN generate_series(1, '.AUTHORS.') a ORDER BY n, random();
    ');
    $readers = [50 => AUTHORS + 1, 200 => AUTHORS + 2, 500 => AUTHORS + 3];
    foreach ($readers as $count => $reader) {
        for ($i = 1; $i <= $count; $i++) {
            // 10 celebrities for everybody, and then ordinary authors
            $following->follow($reader, $i <= CELEBRITIES ? $i * 50 : $i - CELEBRITIES + intdiv($i - CELEBRITIES - 1, 49));
        }
    }

    echo 'First page of 20 posts, ', READS, " reads each, one after another\n\n| Follows | Read | p50 | p99 |\n|---|---|---|---|\n";
    $times = [];
    foreach (['push', 'hybrid'] as $mode) {
        $db->update('UPDATE posts SET pushed = ? WHERE author_id % 50 = 0', [$mode === 'push']);
        foreach ($readers as $reader) {
            $stored->sleep($reader);
            $stored->wake($reader);
        }
        $db->unprepared('VACUUM ANALYZE');
        foreach ($readers as $count => $reader) {
            $first = fn (): array => array_column($home->page($reader)->items, 'id');
            $first() === $plain->page($reader) || throw new RuntimeException("Wrong page for reader {$reader}");
            $ways = [$mode => $first];
            if ($mode === 'hybrid') {
                $bottom = $db->scalar('SELECT floor FROM feeds WHERE user_id = ?', [$reader]);
                $ways['pull'] = fn (): array => $plain->page($reader);
                $ways['hybrid, below the stored part'] = fn (): array => array_column($home->page($reader, $bottom + 1)->items, 'id');
            }
            for ($i = 0; $i < READS; $i++) {
                foreach ($ways as $way => $read) {
                    $start = hrtime(true);
                    $read();
                    $times[$count][$way][] = (hrtime(true) - $start) / 1e6;
                }
            }
        }
    }
    foreach ($times as $count => $ways) {
        foreach ($ways as $way => $values) {
            printf("| %d | %s | %.1f ms | %.1f ms |\n", $count, $way, quantile($values, 0.5), quantile($values, 0.99));
        }
    }

    // One author with 2,000 followers and one with 20,000.
    $big = $db->scalar("INSERT INTO users (name, followers) VALUES ('big', ?) RETURNING id", [FANS]);
    $middle = $db->scalar("INSERT INTO users (name, followers) VALUES ('middle', 2000) RETURNING id");
    $db->insert("INSERT INTO users (name) SELECT 'fan ' || n FROM generate_series(1, ?) n", [FANS]);
    $db->insert('INSERT INTO feeds (user_id) SELECT id FROM users WHERE id > ?', [$middle]);
    $db->insert('INSERT INTO follows (follower_id, author_id) SELECT id, ? FROM users WHERE id > ?', [$big, $middle]);
    $db->insert('INSERT INTO follows (follower_id, author_id) SELECT id, ? FROM users WHERE id > ? ORDER BY id LIMIT 2000', [$middle, $middle]);
    $db->unprepared('VACUUM ANALYZE');
    $push = new Publisher($db, new Settings(celebrityFollowers: PHP_INT_MAX));
    $merge = new Publisher($db, new Settings(celebrityFollowers: 10_000));

    echo "\nFan-out: 10 posts to 2,000 followers each. Feeds keep 20 posts here and are full, so old entries are trimmed too. ", ROUNDS, " rounds\n\n";
    echo "| Workers | Entries per second | Range |\n|---|---|---|\n";
    $publishTen = function () use ($push, $middle): void {
        foreach (range(1, 10) as $n) {
            $push->publish($middle, "post {$n}");
        }
    };
    foreach (range(1, 4) as $ignored) {
        $publishTen();
        race([fanOut(20)]);
    }
    foreach ([1, 2, 4] as $workers) {
        $rates = [];
        for ($round = 0; $round < ROUNDS; $round++) {
            $publishTen();
            $rates[] = 20_000 / race(array_fill(0, $workers, fanOut(20)));
        }
        printf("| %d | %s | %s to %s |\n", $workers, number_format(quantile($rates, 0.5)), number_format(min($rates)), number_format(max($rates)));
    }

    echo "\nOne post by an author with ", number_format(FANS), ' followers. Median of ', ROUNDS, "\n\n| Method | Rows written | Until it is stored for everybody | WAL |\n|---|---|---|---|\n";
    foreach (['push' => [$push, 1], 'merge at read' => [$merge, 0]] as $method => [$publisher, $workers]) {
        [$seconds, $wal, $rows] = [[], [], 0];
        for ($round = 0; $round < ROUNDS; $round++) {
            $db->unprepared('CHECKPOINT');
            $before = $db->scalar('SELECT pg_current_wal_lsn()::text');
            $start = hrtime(true);
            $post = $publisher->publish($big, 'to everybody');
            $published = (hrtime(true) - $start) / 1e9;
            $seconds[] = $published + ($workers > 0 ? race(array_fill(0, $workers, fanOut(400))) : 0);
            $wal[] = (float) $db->scalar('SELECT pg_wal_lsn_diff(pg_current_wal_lsn(), ?::pg_lsn)', [$before]);
            $rows = $db->scalar('SELECT count(*) FROM feed_entries WHERE post_id = ?', [$post]);
        }
        printf("| %s | %s | %.1f ms | %s KB |\n", $method, number_format($rows), 1000 * quantile($seconds, 0.5), number_format(quantile($wal, 0.5) / 1024));
    }

    echo "\nPublishing 200 posts per process, each process as another author. Median of ", ROUNDS, "\n\n| Processes | Ids in commit order | Posts per second |\n|---|---|---|\n";
    foreach ([1, 4] as $processes) {
        $rates = [];
        for ($round = 0; $round < ROUNDS; $round++) {
            foreach (['publish', 'publish-unordered'] as $what) {
                $rates[$what][] = 200 * $processes / race(array_map(fn (int $author): array => [$what, '400', (string) $author, '200'], range(1, $processes)));
            }
        }
        printf("| %d | yes | %s |\n| %d | no | %s |\n", $processes, number_format(quantile($rates['publish'], 0.5)), $processes, number_format(quantile($rates['publish-unordered'], 0.5)));
    }
} finally {
    $db->statement("DROP SCHEMA {$schema} CASCADE");
    $db->disconnect();
    $postgres?->stop();
}
