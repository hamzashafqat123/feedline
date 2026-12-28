<?php

declare(strict_types=1);

namespace Tests;

use App\Feed\FanOut;
use App\Feed\Following;
use App\Feed\HomeFeed;
use App\Feed\Publisher;
use App\Feed\Refusal;
use App\Feed\Settings;
use App\Feed\StoredFeeds;
use App\Feed\Users;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Worker;

/** Every test gets an empty schema of its own in a real PostgreSQL. Nothing is mocked. */
abstract class TestCase extends LaravelTestCase
{
    /** Tests hold this lock to keep workers waiting at a chosen place. */
    protected const GATE = 1;

    protected string $schema;

    protected Settings $settings;

    protected Publisher $publisher;

    protected Following $following;

    protected FanOut $fanOut;

    protected StoredFeeds $feeds;

    protected HomeFeed $home;

    /** @var list<Worker> */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->schema = 'test_'.bin2hex(random_bytes(6));
        config(['database.connections.pgsql.search_path' => $this->schema]);
        config(['database.connections.other' => ['application_name' => 'other'] + config('database.connections.pgsql')]);
        DB::purge();
        DB::statement("CREATE SCHEMA {$this->schema}");
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->useSettings(new Settings);
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            $worker->kill();
        }
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::disconnect('other'); // frees the gate
        DB::statement("DROP SCHEMA {$this->schema} CASCADE");
        DB::disconnect();
        parent::tearDown();
    }

    protected function useSettings(Settings $settings): void
    {
        $this->settings = $settings;
        $db = DB::connection();
        $this->feeds = new StoredFeeds($db, $settings);
        $this->publisher = new Publisher($db, $settings);
        $this->following = new Following($db, $this->feeds);
        $this->fanOut = new FanOut($db, $settings, $this->feeds);
        $this->home = new HomeFeed($db);
    }

    /** @return list<int> */
    protected function addUsers(int $count): array
    {
        $users = new Users(DB::connection());

        return array_map(fn (int $n): int => $users->add("user {$n}"), range(1, $count));
    }

    /**
     * Starts an operating system process with its own database connection and the settings of this test.
     *
     * @param  list<array{string, array<mixed>}>  $steps  what to do, one after another; see steps.php
     * @param  array<string, mixed>  $options
     */
    protected function worker(array $steps, array $options = []): Worker
    {
        return $this->workers[] = new Worker($this->schema, $steps, $options + ['settings' => get_object_vars($this->settings)]);
    }

    /** Runs all jobs in this process, and returns the number of batches. */
    protected function drain(): int
    {
        for ($batches = 0; $this->fanOut->work() !== null; $batches++);

        return $batches;
    }

    protected function closeGate(): void
    {
        DB::connection('other')->select('SELECT pg_advisory_lock(?)', [self::GATE]);
    }

    protected function openGate(): void
    {
        DB::connection('other')->select('SELECT pg_advisory_unlock(?)', [self::GATE]);
    }

    /** Waits until PostgreSQL itself reports that all of these workers are waiting at the gate. */
    protected function waitUntilAtGate(Worker ...$workers): void
    {
        $this->waitUntilWaiting($workers, fn (string $query): bool => str_contains($query, 'pg_advisory_lock_shared'), 'the gate');
    }

    /** The same for a lock that another transaction holds. */
    protected function waitUntilBlocked(Worker ...$workers): void
    {
        $this->waitUntilWaiting($workers, fn (string $query): bool => ! str_contains($query, 'pg_advisory_lock_shared'), 'a lock');
    }

    protected function waitUntilPaused(Worker $worker): void
    {
        $this->waitFor(function () use ($worker): bool {
            $worker->assertStillRunning();

            return $worker->hasPaused();
        }, 'the worker to reach its place');
    }

    /** Kills it, and waits until PostgreSQL has rolled back its transaction. */
    protected function killAndWait(Worker $worker): void
    {
        $worker->kill();
        $this->waitFor(
            fn (): bool => DB::connection('other')->table('pg_catalog.pg_stat_activity')->where('application_name', $worker->name)->doesntExist(),
            'PostgreSQL to notice',
        );
    }

    protected function waitFor(callable $condition, string $what): void
    {
        $deadline = microtime(true) + (int) (getenv('TEST_PATIENCE') ?: 100);
        while (! $condition()) {
            if (microtime(true) > $deadline) {
                $this->fail("Gave up waiting for {$what}.");
            }
            usleep(10_000);
        }
    }

    /**
     * Reads a feed page by page to the end.
     *
     * @param  ?callable(): void  $between  what happens after each page
     * @return list<int> post ids
     */
    protected function scroll(int $user, int $limit = 3, ?callable $between = null): array
    {
        return array_column($this->scrollItems($user, $limit, $between), 'id');
    }

    /** @return list<array{id: int, author_id: int, author: string, body: string, created_at: string, source: string}> */
    protected function scrollItems(int $user, int $limit = 3, ?callable $between = null): array
    {
        $items = [];
        $before = null;
        do {
            $page = $this->home->page($user, $before, $limit);
            $this->assertLessThanOrEqual($limit, count($page->items));
            $this->assertTrue($before === null || $page->next === null || $page->next < $before, 'The cursor does not move down');
            array_push($items, ...$page->items);
            $before = $page->next;
            $between === null || $between();
        } while ($before !== null);

        return $items;
    }

    /**
     * The definition of a feed: what a plain query over follows and posts gives.
     *
     * @return list<int>
     */
    protected function plainFeed(int $user): array
    {
        return array_column(DB::select('
            SELECT p.id FROM posts p JOIN follows f ON f.author_id = p.author_id
            WHERE f.follower_id = ? AND p.deleted_at IS NULL ORDER BY p.id DESC', [$user]), 'id');
    }

    /** Every feed is right, and the stored part keeps the rule that StoredFeeds describes. */
    protected function assertFeedsAreRight(int $limit = 3): void
    {
        foreach (DB::table('users')->pluck('id') as $user) {
            $this->assertSame($this->plainFeed($user), $this->scroll($user, $limit), "The feed of user {$user}");
        }
        $this->assertStoredFeedsAreComplete();
    }

    protected function assertStoredFeedsAreComplete(): void
    {
        $missing = DB::select('
            SELECT f.follower_id, p.id AS post_id FROM follows f
            JOIN feeds ON feeds.user_id = f.follower_id
            JOIN posts p ON p.author_id = f.author_id AND p.pushed AND p.deleted_at IS NULL AND p.id > feeds.floor
            WHERE NOT EXISTS (SELECT 1 FROM feed_entries e WHERE e.user_id = f.follower_id AND e.post_id = p.id)');
        $this->assertSame([], $missing, 'Pushed posts that are missing in a stored feed');
    }

    /** @return list<int> who has this post stored */
    protected function storedFor(int $post): array
    {
        return array_column(DB::select('SELECT user_id FROM feed_entries WHERE post_id = ? ORDER BY user_id', [$post]), 'user_id');
    }

    protected function assertRefused(string $reason, callable $call): void
    {
        try {
            $call();
        } catch (Refusal $e) {
            $this->assertSame($reason, $e->reason);

            return;
        }
        $this->fail("Expected a refusal: {$reason}");
    }

    /**
     * @param  array<Worker>  $workers
     * @param  callable(string): bool  $isAtPlace
     */
    private function waitUntilWaiting(array $workers, callable $isAtPlace, string $what): void
    {
        $names = array_map(fn (Worker $worker): string => $worker->name, $workers);
        $this->waitFor(function () use ($workers, $names, $isAtPlace): bool {
            foreach ($workers as $worker) {
                $worker->assertStillRunning();
            }
            // Not on the first connection: inside a transaction, PostgreSQL keeps showing the first look at this view.
            $waiting = DB::connection('other')->table('pg_catalog.pg_stat_activity')
                ->whereIn('application_name', $names)->where('wait_event_type', 'Lock')->pluck('query');

            return $waiting->filter($isAtPlace)->count() === count($names);
        }, "the workers to wait for {$what}");
    }
}
