<?php

declare(strict_types=1);

/*
 * One process with its own database connection. It reads its steps as JSON from stdin and prints one line of JSON
 * for each result. It loads the feed classes without the rest of Laravel, to stay small.
 */

use App\Feed\Batch;
use App\Feed\FanOut;
use App\Feed\Following;
use App\Feed\HomeFeed;
use App\Feed\Publisher;
use App\Feed\Settings;
use App\Feed\StoredFeeds;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\ConfigurationUrlParser;
use Tests\Support\RandomUser;

require __DIR__.'/../../vendor/autoload.php';

$config = require __DIR__.'/../../config/database.php';
$connect = fn (): Connection => (new ConnectionFactory(new Container))
    ->make((new ConfigurationUrlParser)->parseConfiguration($config['connections']['pgsql']), 'pgsql');
$db = $connect();
$job = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

$settings = new Settings(...$job['settings']);
$feeds = new StoredFeeds($db, $settings);
$fanOut = new FanOut($db, $settings, $feeds);
$publisher = new Publisher($db, $settings);
$following = new Following($db, $feeds);

$say = function (mixed $result): void {
    echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
};

// What happens after a statement: "stop" is for a worker that will be killed. "gate" waits until the test opens the gate.
$events = new Dispatcher;
$db->setEventDispatcher($events);
$stop = function () use ($say): never {
    $say('paused');
    sleep(600);
    exit(1);
};
$waitAtGate = fn (): array => $db->select('SELECT pg_advisory_lock_shared(1), pg_advisory_unlock_shared(1)');
$writes = 0;
$events->listen(QueryExecuted::class, function (QueryExecuted $query) use (&$writes, &$job, $stop, $waitAtGate): void {
    $sql = ltrim($query->sql);
    if (isset($job['stopAfterWrite']) && $query->connection->transactionLevel() > 0 && ! str_starts_with($sql, 'SELECT') && ++$writes === $job['stopAfterWrite']) {
        $stop();
    }
    if (isset($job['gateAfter']) && str_contains($sql, $job['gateAfter'])) {
        unset($job['gateAfter']);
        $waitAtGate();
    }
    if (isset($job['pauses']) && str_contains($sql, $job['pauses'])) {
        usleep(random_int(0, 20_000)); // stretches a race; no test depends on how long
    }
    if (getenv('TEST_PAUSES') && random_int(1, 10) === 1) {
        usleep(random_int(0, 200_000));
    }
});
if ($job['stopAfterCommit'] ?? false) {
    $events->listen(TransactionCommitted::class, $stop);
}

$db->getPdo();
foreach ($job['steps'] as [$method, $arguments]) {
    try {
        $say(match ($method) {
            'gate' => $waitAtGate() === [],
            'work' => (function () use ($fanOut): ?array {
                $batch = $fanOut->work();

                return $batch instanceof Batch ? get_object_vars($batch) : null;
            })(),
            'workUntilEmpty' => (function () use ($fanOut): int {
                for ($written = 0; ($batch = $fanOut->work()) !== null; $written += $batch->written);

                return $written;
            })(),
            'workForever' => (function () use ($fanOut): never {
                while (true) {
                    if ($fanOut->work() === null) {
                        usleep(5_000);
                    }
                }
            })(),
            'push' => $db->transaction(fn (): array => $fanOut->push(...$arguments)),
            'publish' => $publisher->publish(...$arguments),
            'publishMany' => array_map(fn (int $n): int => $publisher->publish($arguments[0], "post {$n}"), range(1, $arguments[1])),
            'follow' => $following->follow(...$arguments),
            'unfollow' => $following->unfollow(...$arguments),
            'wake' => $feeds->wake(...$arguments),
            'random' => (new RandomUser($db, new HomeFeed($db), $publisher, $following, $feeds))->run(...$arguments),
            default => throw new InvalidArgumentException(json_encode($method, JSON_THROW_ON_ERROR)),
        });
    } catch (PDOException $e) {
        // Deadlocks and broken constraints show up here. No test accepts them.
        $say(['sqlstate' => $e->errorInfo[0] ?? $e->getCode(), 'detail' => $e->getMessage()]);
    }
}
