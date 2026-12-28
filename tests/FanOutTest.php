<?php

declare(strict_types=1);

namespace Tests;

use App\Feed\Settings;
use Illuminate\Support\Facades\DB;

final class FanOutTest extends TestCase
{
    /** @var list<int> */
    private array $fans;

    private int $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSettings(new Settings(celebrityFollowers: 100, batch: 3, stored: 5, trimEvery: 1));
        [$this->author, $this->fans] = [$this->addUsers(1)[0], $this->addUsers(7)];
        foreach ($this->fans as $fan) {
            $this->following->follow($fan, $this->author);
        }
    }

    public function test_a_post_is_visible_before_during_and_after_its_fan_out(): void
    {
        $post = $this->publisher->publish($this->author, 'hello');
        foreach ([3, 6, 7] as $stored) {
            $this->assertFeedsAreRight();
            $this->assertSame('merged', $this->home->page($this->fans[6])->items[0]['source']);
            $this->fanOut->work();
            $this->assertCount($stored, $this->storedFor($post));
        }
        $this->assertSame('stored', $this->home->page($this->fans[0])->items[0]['source']);
        $this->assertNull($this->fanOut->work());
        $this->assertFeedsAreRight();
    }

    public function test_the_last_batch_may_be_exactly_full(): void
    {
        $this->following->unfollow($this->fans[0], $this->author);
        $post = $this->publisher->publish($this->author, 'six followers, batches of three');

        $this->assertSame(3, $this->drain());
        $this->assertCount(6, $this->storedFor($post));
        $this->assertFeedsAreRight();
    }

    public function test_a_celebrity_post_is_not_pushed(): void
    {
        $this->useSettings(new Settings(celebrityFollowers: 7));
        $post = $this->publisher->publish($this->author, 'hello, everybody');

        $this->assertNull($this->fanOut->work());
        $this->assertSame([], $this->storedFor($post));
        $this->assertSame('merged', $this->home->page($this->fans[0])->items[0]['source']);
        $this->assertFeedsAreRight();
    }

    public function test_an_author_who_becomes_a_celebrity_in_the_middle(): void
    {
        $this->useSettings(new Settings(celebrityFollowers: 8, batch: 3));
        $before = $this->publisher->publish($this->author, 'before');
        $this->fanOut->work();
        [$eighth] = $this->addUsers(1);
        $this->following->follow($eighth, $this->author);
        $during = $this->publisher->publish($this->author, 'the first one that is not pushed');

        $this->assertFeedsAreRight();
        $batch = $this->fanOut->work();
        $this->assertSame([0, true], [$batch?->written, $batch?->done]);
        $this->assertNull($this->fanOut->work());
        // Three feeds have the first post stored, and all eight readers merge it. Nobody sees it twice.
        $this->assertSame(array_slice($this->fans, 0, 3), array_values(array_diff($this->storedFor($before), [$eighth])));
        $this->assertSame([$during, $before], $this->scroll($this->fans[0], 1));
        $this->assertFeedsAreRight();

        // And back. New posts are pushed again, and the old ones are still merged.
        $this->following->unfollow($eighth, $this->author);
        $after = $this->publisher->publish($this->author, 'after');
        $this->assertSame(3, $this->drain());
        $this->assertSame($this->fans, $this->storedFor($after));
        $sources = array_column($this->scrollItems($this->fans[5]), 'source', 'id');
        $this->assertSame([$after => 'stored', $during => 'merged', $before => 'merged'], $sources);
        $this->assertFeedsAreRight();
    }

    public function test_a_job_that_runs_again_from_the_start_changes_nothing(): void
    {
        $post = $this->publisher->publish($this->author, 'hello');
        $this->drain();
        DB::insert('INSERT INTO fanout_jobs (post_id) VALUES (?)', [$post]);

        $written = 0;
        while ($batch = $this->fanOut->work()) {
            $written += $batch->written;
        }
        $this->assertSame(0, $written);
        $this->assertSame($this->fans, $this->storedFor($post));
        $this->assertFeedsAreRight();
    }

    public function test_a_job_that_runs_after_newer_posts_keeps_the_order(): void
    {
        $other = $this->addUsers(1)[0];
        $this->following->follow($this->fans[0], $other);
        $late = $this->publisher->publish($this->author, 'its worker is slow');
        DB::beginTransaction();
        DB::selectOne('SELECT * FROM fanout_jobs WHERE post_id = ? FOR UPDATE', [$late]);
        $newer = $this->worker([['publish', [$other, 'newer']], ['workUntilEmpty', []]])->results()[0];
        $this->assertSame([$newer, $late], $this->scroll($this->fans[0], 1));
        DB::commit();
        $this->assertSame(3, $this->drain());

        $this->assertSame([$newer, $late], $this->scroll($this->fans[0], 1));
        $this->assertFeedsAreRight();
    }

    public function test_a_job_that_runs_after_its_place_was_trimmed_writes_nothing(): void
    {
        $other = $this->addUsers(1)[0];
        $this->following->follow($this->fans[0], $other);
        $this->publisher->publish($this->author, 'oldest');
        $late = $this->publisher->publish($this->author, 'its worker is slow');
        $this->drain();
        DB::table('feed_entries')->where('post_id', $late)->delete();
        DB::update('UPDATE posts SET pushed = false WHERE id = ?', [$late]);
        for ($i = 0; $i < 7; $i++) {
            $this->publisher->publish($other, "newer {$i}");
        }
        $this->drain();
        DB::insert('INSERT INTO fanout_jobs (post_id) VALUES (?)', [$late]);
        $written = 0;
        while ($batch = $this->fanOut->work()) {
            $written += $batch->written;
        }

        // Everybody but the first fan, whose feed has newer posts only.
        $this->assertSame(6, $written);
        $this->assertSame(array_slice($this->fans, 1), $this->storedFor($late));
        $this->assertFeedsAreRight(2);
    }

    public function test_deleted_in_the_middle(): void
    {
        $post = $this->publisher->publish($this->author, 'a mistake');
        $this->fanOut->work();
        $this->publisher->delete($post);

        $this->assertSame([], $this->scroll($this->fans[0]));
        $this->assertSame([], $this->scroll($this->fans[6]));
        $this->assertSame(1, $this->drain());
        $this->assertCount(3, $this->storedFor($post));
        $this->assertSame('', DB::table('posts')->where('id', $post)->value('body'));
        $this->assertRefused('unknown-post', fn () => $this->publisher->delete($post));
        $this->assertFeedsAreRight();
    }

    public function test_deleting_leaves_no_hole_in_a_page(): void
    {
        $posts = array_map(fn (int $n): int => $this->publisher->publish($this->author, "{$n}"), range(1, 5));
        $this->drain();
        $this->publisher->delete($posts[3]);

        $page = $this->home->page($this->fans[0], null, 3);
        $this->assertSame([$posts[4], $posts[2], $posts[1]], array_column($page->items, 'id'));
        $this->assertSame([$posts[0]], array_column($this->home->page($this->fans[0], $page->next, 3)->items, 'id'));
    }

    public function test_follow_and_unfollow_while_the_fan_out_runs(): void
    {
        [$passed, $ahead] = [$this->fans[0], $this->fans[6]];
        $post = $this->publisher->publish($this->author, 'hello');
        $this->fanOut->work();
        $this->following->unfollow($passed, $this->author);
        $this->following->unfollow($ahead, $this->author);
        $this->assertSame([[], []], [$this->scroll($passed), $this->scroll($ahead)]);

        // The worker has already passed the first one and will not come back.
        $this->following->follow($passed, $this->author);
        $this->drain();
        $this->assertSame([[$post], []], [$this->scroll($passed), $this->scroll($ahead)]);
        $this->assertSame(array_slice($this->fans, 0, 6), $this->storedFor($post));
        $this->assertFeedsAreRight();
    }
}
