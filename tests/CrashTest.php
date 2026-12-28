<?php

declare(strict_types=1);

namespace Tests;

use App\Feed\Settings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/** Processes are killed for real, at chosen places. */
final class CrashTest extends TestCase
{
    /** 4 batches of 3 writes (entries, trim, progress), and one more in the last: marked as pushed, and the job removed. */
    private const WRITES = 13;

    /** @var list<int> */
    private array $fans;

    private int $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSettings(new Settings(celebrityFollowers: 100, batch: 3, stored: 5, trimEvery: 1));
        [$this->author, $this->fans] = [$this->addUsers(1)[0], $this->addUsers(10)];
        foreach ($this->fans as $fan) {
            $this->following->follow($fan, $this->author);
        }
    }

    /** @return iterable<string, array{int}> */
    public static function writes(): iterable
    {
        foreach (range(1, self::WRITES) as $n) {
            yield "write {$n}" => [$n];
        }
    }

    #[DataProvider('writes')]
    public function test_a_worker_killed_after_any_write_is_replaced_without_a_gap_or_a_repeat(int $write): void
    {
        $post = $this->publisher->publish($this->author, 'hello');
        $worker = $this->worker([['workUntilEmpty', []]], ['stopAfterWrite' => $write]);
        $this->waitUntilPaused($worker);
        $committed = 3 * min(3, intdiv($write - 1, 3));
        $this->assertCount($committed, $this->storedFor($post), 'Only whole batches are visible');
        $this->assertFeedsAreRight();
        $this->killAndWait($worker);
        $this->assertFeedsAreRight();

        // The next worker writes exactly what is missing, so it did not start again from the beginning.
        $this->assertSame(10 - $committed, $this->worker([['workUntilEmpty', []]])->result());
        $this->assertSame($this->fans, $this->storedFor($post));
        $this->assertTrue(DB::table('posts')->where('id', $post)->value('pushed'));
        $this->assertFeedsAreRight();
    }

    public function test_there_are_no_other_writes(): void
    {
        $this->publisher->publish($this->author, 'hello');
        $worker = $this->worker([['workUntilEmpty', []]], ['stopAfterWrite' => self::WRITES + 1]);

        $this->assertSame(10, $worker->result());
    }

    public function test_an_author_killed_before_the_commit_leaves_nothing(): void
    {
        // The post is written by a WITH statement, which counts as a write.
        $worker = $this->worker([['publish', [$this->author, 'never saved']]], ['stopAfterWrite' => 1]);
        $this->waitUntilPaused($worker);
        $next = $this->worker([['publish', [$this->author, 'saved']]]);
        $this->waitUntilBlocked($next);
        $this->killAndWait($worker);

        $post = $next->result();
        $this->assertSame([$post], $this->scroll($this->fans[0]));
        $this->assertSame([$post], DB::table('fanout_jobs')->pluck('post_id')->all());
    }

    public function test_an_author_killed_right_after_the_commit_leaves_the_post_and_its_job(): void
    {
        $worker = $this->worker([['publish', [$this->author, 'saved']]], ['stopAfterCommit' => true]);
        $this->waitUntilPaused($worker);
        $worker->kill();

        $this->assertDatabaseCount('posts', 1);
        $this->assertSame(DB::table('posts')->pluck('id')->all(), DB::table('fanout_jobs')->pluck('post_id')->all());
        $this->assertSame(4, $this->drain());
        $this->assertFeedsAreRight();
    }

    public function test_killed_in_the_middle_of_waking_up(): void
    {
        $this->publisher->publish($this->author, 'while the reader slept');
        $this->feeds->sleep($this->fans[0]);
        $this->drain();
        $worker = $this->worker([['wake', [$this->fans[0]]]], ['stopAfterWrite' => 1]);
        $this->waitUntilPaused($worker);
        $this->killAndWait($worker);

        $this->assertTrue($this->home->page($this->fans[0])->wake, 'The next read tries again');
        $this->assertFeedsAreRight();
        $this->feeds->wake($this->fans[0]);
        $this->assertSame('stored', $this->home->page($this->fans[0])->items[0]['source']);
        $this->assertFeedsAreRight();
    }

    /** The command itself, with all of Laravel, rather than the small process of the other tests. */
    public function test_the_worker_command_is_killed_and_started_again(): void
    {
        $command = fn (): Process => new Process(
            [PHP_BINARY, 'artisan', 'feed:work', '--stop-when-empty'], base_path(),
            ['DB_SCHEMA' => $this->schema, 'DB_APPLICATION_NAME' => 'command_'.$this->schema, 'FEED_BATCH' => '3'], timeout: 200,
        );
        $posts = array_map(fn (int $n): int => $this->publisher->publish($this->author, "{$n}"), range(1, 4));

        // It does two batches and hangs in the third, because this transaction has not decided about an entry yet.
        DB::beginTransaction();
        DB::insert('INSERT INTO feed_entries VALUES (?, ?, ?)', [$this->fans[7], $posts[0], $this->author]);
        $first = $command();
        $first->start();
        $this->waitFor(function () use ($first): bool {
            $this->assertTrue($first->isRunning(), $first->getErrorOutput().$first->getOutput());

            return DB::connection('other')->table('pg_catalog.pg_stat_activity')
                ->where(['application_name' => 'command_'.$this->schema, 'wait_event_type' => 'Lock'])->exists();
        }, 'the command to reach the third batch');
        $first->signal(9);
        $first->wait();
        DB::rollBack();

        $this->assertSame(0, $command()->run());
        foreach ($posts as $post) {
            $this->assertSame($this->fans, $this->storedFor($post));
        }
        $this->assertFeedsAreRight();
    }
}
