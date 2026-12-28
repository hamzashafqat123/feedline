<?php

declare(strict_types=1);

namespace Tests;

use App\Feed\Settings;
use Illuminate\Support\Facades\DB;

/** Two processes at the same place at the same time. Locks decide when each goes on, never a delay. */
final class RaceTest extends TestCase
{
    /** @var list<int> */
    private array $fans;

    private int $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSettings(new Settings(celebrityFollowers: 100, batch: 3, stored: 50, trimEvery: 1));
        [$this->author, $this->fans] = [$this->addUsers(1)[0], $this->addUsers(5)];
        foreach ($this->fans as $fan) {
            $this->following->follow($fan, $this->author);
        }
        $this->closeGate();
    }

    public function test_a_second_worker_leaves_a_job_alone_and_takes_the_next_one(): void
    {
        $post = $this->publisher->publish($this->author, 'one');
        $first = $this->worker([['workUntilEmpty', []]], ['gateAfter' => 'INTO feed_entries']);
        $this->waitUntilAtGate($first);

        $this->assertNull($this->worker([['work', []]])->result());
        $next = $this->publisher->publish($this->author, 'two');
        $this->assertSame(5, $this->worker([['workUntilEmpty', []]])->result());
        $this->assertSame([[], $this->fans], [$this->storedFor($post), $this->storedFor($next)]);
        $this->assertFeedsAreRight();

        $this->openGate();
        $this->assertSame(5, $first->result());
        $this->assertFeedsAreRight();
    }

    /** As if a queue had delivered the same batch twice: both are inside it, and one waits for the other's rows. */
    public function test_two_workers_write_the_same_batch_at_once(): void
    {
        $post = $this->publisher->publish($this->author, 'hello');
        $first = $this->worker([['push', [$post, $this->author, 0]]], ['gateAfter' => 'INTO feed_entries']);
        $this->waitUntilAtGate($first);
        $second = $this->worker([['push', [$post, $this->author, 0]]]);
        $this->waitUntilBlocked($second);
        $this->openGate();

        $this->assertSame([[3, $this->fans[2], 3], [3, $this->fans[2], 0]], [$first->result(), $second->result()]);
        $this->assertSame(array_slice($this->fans, 0, 3), $this->storedFor($post));
        $this->assertFeedsAreRight();
    }

    public function test_the_second_copy_of_a_batch_takes_over_if_the_first_is_killed(): void
    {
        $post = $this->publisher->publish($this->author, 'hello');
        $first = $this->worker([['push', [$post, $this->author, 0]]], ['stopAfterWrite' => 1]);
        $this->waitUntilPaused($first);
        $second = $this->worker([['push', [$post, $this->author, 0]]]);
        $this->waitUntilBlocked($second);
        $first->kill();

        $this->assertSame([3, $this->fans[2], 3], $second->result());
        $this->assertSame(array_slice($this->fans, 0, 3), $this->storedFor($post));
        $this->assertFeedsAreRight();
    }

    /** Without the lock, the second post would be visible first, and the first would appear below it later. */
    public function test_a_post_whose_commit_is_late_cannot_appear_below_a_newer_one(): void
    {
        $other = $this->addUsers(1)[0];
        $this->following->follow($this->fans[0], $other);
        $slow = $this->worker([['publish', [$this->author, 'slow to commit']]], ['gateAfter' => 'INTO posts']);
        $this->waitUntilAtGate($slow);
        $quick = $this->worker([['publish', [$other, 'quick']]]);
        $this->waitUntilBlocked($quick);
        $this->assertSame([], $this->scroll($this->fans[0]));
        $this->openGate();

        $this->assertLessThan($quick->result(), $slow->result());
        $this->assertSame([$quick->result(), $slow->result()], $this->scroll($this->fans[0]));
    }

    public function test_a_follow_that_is_not_committed_when_the_author_posts(): void
    {
        [$new] = $this->addUsers(1);
        $follow = $this->worker([['follow', [$new, $this->author]]], ['gateAfter' => 'INTO feed_entries']);
        $this->waitUntilAtGate($follow);
        $publish = $this->worker([['publish', [$this->author, 'hello']], ['workUntilEmpty', []]]);
        $this->waitUntilBlocked($publish);
        $this->openGate();

        $this->assertTrue($follow->result());
        $this->assertSame(6, $publish->results()[1]);
        $this->assertFeedsAreRight();
        $this->assertSame('stored', $this->home->page($new)->items[0]['source']);
    }

    public function test_a_post_that_is_not_committed_when_somebody_follows(): void
    {
        [$new] = $this->addUsers(1);
        $publish = $this->worker([['publish', [$this->author, 'hello']]], ['gateAfter' => 'INTO posts']);
        $this->waitUntilAtGate($publish);
        $follow = $this->worker([['follow', [$new, $this->author]]]);
        $this->waitUntilBlocked($follow);
        $this->openGate();

        $this->assertTrue($follow->result());
        $this->assertSame([$publish->result()], $this->scroll($new));
        $this->assertSame([$new], $this->storedFor($publish->result()));
        $this->drain();
        $this->assertFeedsAreRight();
    }

    /** The unfollow commits while a batch that still counts this follower is open. */
    public function test_unfollow_and_follow_again_while_a_batch_is_open(): void
    {
        $post = $this->publisher->publish($this->author, 'hello');
        $worker = $this->worker([['workUntilEmpty', []]], ['gateAfter' => 'INTO feed_entries']);
        $this->waitUntilAtGate($worker);
        $this->following->unfollow($this->fans[1], $this->author);
        $this->assertSame([], $this->scroll($this->fans[1]));
        $follow = $this->worker([['follow', [$this->fans[1], $this->author]]]);
        $this->waitUntilBlocked($follow); // it wants to store the same entry
        $this->openGate();

        $this->assertTrue($follow->result());
        $worker->result();
        $this->assertSame($this->fans, $this->storedFor($post));
        $this->assertFeedsAreRight();
    }

    /** While the feed is being filled, a new post is published and pushed to the end. */
    public function test_a_post_during_waking_up_is_stored(): void
    {
        $reader = $this->fans[0];
        $old = $this->publisher->publish($this->author, 'old');
        $this->feeds->sleep($reader);
        $this->drain();
        $wake = $this->worker([['wake', [$reader]]], ['gateAfter' => 'INTO feed_entries']);
        $this->waitUntilAtGate($wake);
        $new = $this->publisher->publish($this->author, 'new');
        $this->drain();
        $this->assertSame([$new, $old], $this->scroll($reader));
        $this->openGate();

        $wake->results();
        $this->assertSame([$new => 'stored', $old => 'stored'], array_column($this->scrollItems($reader), 'source', 'id'));
        $this->assertFeedsAreRight();
    }

    /** A feed falls asleep while a worker is about to trim it. A floor would now promise entries that are gone. */
    public function test_a_feed_that_falls_asleep_during_a_trim(): void
    {
        $this->useSettings(new Settings(batch: 3, stored: 1, trimEvery: 1));
        $reader = $this->fans[0];
        foreach (['a', 'b', 'c'] as $body) {
            $this->publisher->publish($this->author, $body);
        }
        $worker = $this->worker([['workUntilEmpty', []]], ['gateAfter' => 'INTO feed_entries']);
        $this->waitUntilAtGate($worker);
        $this->feeds->sleep($reader);
        $this->openGate();
        $worker->result();

        $this->assertNull(DB::table('feeds')->where('user_id', $reader)->value('floor'));
        $this->assertFeedsAreRight();
        $this->feeds->wake($reader);
        $this->assertFeedsAreRight();
    }
}
