<?php

declare(strict_types=1);

namespace Tests;

use App\Feed\Settings;
use Illuminate\Support\Facades\DB;

final class StoredFeedsTest extends TestCase
{
    private int $reader;

    private int $author;

    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSettings(new Settings(celebrityFollowers: 100, batch: 10, stored: 5, trimEvery: 1));
        [$this->reader, $this->author, $this->other] = $this->addUsers(3);
    }

    public function test_a_feed_keeps_the_newest_posts_and_the_rest_comes_from_a_query(): void
    {
        $this->following->follow($this->reader, $this->author);
        $posts = $this->publishMany($this->author, 12);
        $this->drain();

        $this->assertSame(5, $this->entries());
        $this->assertSame($posts[6], $this->floor());
        $items = $this->scrollItems($this->reader, 4);
        $this->assertSame(array_reverse($posts), array_column($items, 'id'));
        $this->assertSame(['stored' => 5, 'older' => 7], array_count_values(array_column($items, 'source')));
    }

    public function test_following_stores_a_bounded_number_of_older_posts(): void
    {
        $posts = $this->publishMany($this->author, 9);
        $this->drain();
        $this->following->follow($this->reader, $this->author);

        $this->assertSame(5, $this->entries());
        $this->assertSame($posts[3], $this->floor());
        $this->assertSame(array_reverse($posts), $this->scroll($this->reader));
        $this->assertFeedsAreRight();
    }

    public function test_following_a_second_author_mixes_the_older_posts_in(): void
    {
        $this->following->follow($this->reader, $this->author);
        $posts = [];
        for ($i = 0; $i < 6; $i++) {
            array_push($posts, ...$this->publishMany($this->author, 1), ...$this->publishMany($this->other, 1));
        }
        $this->drain();
        $this->following->follow($this->reader, $this->other);

        $this->assertSame(5, $this->entries());
        $this->assertSame(array_reverse($posts), $this->scroll($this->reader));
        $this->assertFeedsAreRight();
    }

    public function test_following_a_celebrity_stores_nothing(): void
    {
        $this->useSettings(new Settings(celebrityFollowers: 0));
        $posts = $this->publishMany($this->author, 3);
        $this->following->follow($this->reader, $this->author);

        $this->assertSame(0, $this->entries());
        $this->assertSame(array_reverse($posts), $this->scroll($this->reader));
    }

    public function test_unfollowing_hides_and_removes_the_posts(): void
    {
        $this->following->follow($this->reader, $this->author);
        $this->following->follow($this->reader, $this->other);
        $this->publishMany($this->author, 2);
        $kept = $this->publishMany($this->other, 2);
        $this->drain();
        $this->assertTrue($this->following->unfollow($this->reader, $this->author));

        $this->assertSame(array_reverse($kept), $this->scroll($this->reader));
        $this->assertSame(2, $this->entries());
        $this->assertFalse($this->following->unfollow($this->reader, $this->author));
    }

    public function test_an_entry_that_was_left_over_is_not_shown(): void
    {
        [$post] = $this->publishMany($this->author, 1);
        // A slow worker can still write one after the unfollow.
        DB::insert('INSERT INTO feed_entries VALUES (?, ?, ?)', [$this->reader, $post, $this->author]);

        $this->assertSame([], $this->scroll($this->reader));
        $this->following->follow($this->reader, $this->author);
        $this->assertSame([$post], $this->scroll($this->reader));
    }

    public function test_a_sleeping_feed_is_skipped_but_still_right_and_wakes_up(): void
    {
        $this->following->follow($this->reader, $this->author);
        $posts = $this->publishMany($this->author, 3);
        $this->drain();
        DB::update("UPDATE feeds SET last_read_at = now() - interval '31 days' WHERE user_id = ?", [$this->reader]);
        $this->assertSame(1, $this->feeds->sleepUnreadFor(30));
        array_push($posts, ...$this->publishMany($this->author, 4));
        $this->drain();

        $this->assertSame(0, $this->entries());
        $page = $this->home->page($this->reader);
        $this->assertTrue($page->wake);
        $this->assertSame(array_reverse($posts), array_column($page->items, 'id'));
        $this->assertSame(['older'], array_unique(array_column($page->items, 'source')));

        $this->feeds->wake($this->reader);
        $this->assertSame([5, $posts[1]], [$this->entries(), $this->floor()]);
        $this->assertFalse($this->home->page($this->reader)->wake);
        array_push($posts, ...$this->publishMany($this->author, 1));
        $this->drain();
        $this->assertSame('stored', $this->home->page($this->reader)->items[0]['source']);
        $this->assertSame(array_reverse($posts), $this->scroll($this->reader));
        $this->assertFeedsAreRight();
    }

    /** A process died between the two steps of waking up. New entries arrive, but older ones are still missing. */
    public function test_a_feed_that_was_never_filled_gets_no_floor(): void
    {
        $this->useSettings(new Settings(stored: 1, trimEvery: 1));
        $this->following->follow($this->reader, $this->author);
        $this->feeds->sleep($this->reader);
        [$late] = $this->publishMany($this->author, 1);
        DB::delete('DELETE FROM fanout_jobs'); // its worker is slow, and comes back below
        [$missed] = $this->publishMany($this->author, 1);
        $this->drain();
        DB::update('UPDATE feeds SET awake = true WHERE user_id = ?', [$this->reader]);
        DB::insert('INSERT INTO fanout_jobs (post_id) VALUES (?)', [$late]);
        [$new] = $this->publishMany($this->author, 1);
        $this->drain();

        $this->assertNull($this->floor());
        $this->assertSame([$new, $missed, $late], $this->scroll($this->reader));
        $this->feeds->wake($this->reader);
        $this->assertSame([$new, $missed, $late], $this->scroll($this->reader));
        $this->assertFeedsAreRight();
    }

    public function test_waking_twice_does_not_lower_the_floor(): void
    {
        $this->following->follow($this->reader, $this->author);
        $this->publishMany($this->author, 8);
        $this->drain();
        $floor = $this->floor();
        $this->feeds->wake($this->reader);

        $this->assertSame($floor, $this->floor());
    }

    public function test_follows_are_counted_once(): void
    {
        $followers = fn (): int => DB::table('users')->where('id', $this->author)->value('followers');
        $this->assertTrue($this->following->follow($this->reader, $this->author));
        $this->assertFalse($this->following->follow($this->reader, $this->author));
        $this->assertSame(1, $followers());
        $this->following->unfollow($this->reader, $this->author);
        $this->following->unfollow($this->reader, $this->author);
        $this->assertSame(0, $followers());
    }

    public function test_requests_that_make_no_sense_are_refused(): void
    {
        $this->assertRefused('self-follow', fn () => $this->following->follow($this->reader, $this->reader));
        $this->assertRefused('unknown-user', fn () => $this->following->follow($this->reader, 999));
        $this->assertRefused('unknown-user', fn () => $this->following->follow(999, $this->reader));
        $this->assertRefused('unknown-user', fn () => $this->publisher->publish(999, 'x'));
        $this->assertRefused('unknown-user', fn () => $this->home->page(999));
        $this->assertRefused('unknown-post', fn () => $this->publisher->delete(999));
    }

    /** @return list<int> */
    private function publishMany(int $author, int $count): array
    {
        return array_map(fn (int $n): int => $this->publisher->publish($author, "post {$n}"), range(1, $count));
    }

    private function entries(): int
    {
        return DB::table('feed_entries')->where('user_id', $this->reader)->count();
    }

    private function floor(): ?int
    {
        return DB::table('feeds')->where('user_id', $this->reader)->value('floor');
    }
}
