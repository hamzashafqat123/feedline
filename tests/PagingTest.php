<?php

declare(strict_types=1);

namespace Tests;

use App\Feed\Settings;
use Illuminate\Support\Facades\DB;
use Tests\Support\Worker;

/** A cursor must neither repeat nor skip a post, whatever happens between two pages. */
final class PagingTest extends TestCase
{
    private int $reader;

    /** @var list<int> */
    private array $authors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useSettings(new Settings(celebrityFollowers: 3, batch: 2, stored: 6, trimEvery: 1));
        [$this->reader, $fan, $other] = $this->addUsers(3);
        $this->authors = $this->addUsers(3);
        foreach ($this->authors as $author) {
            $this->following->follow($this->reader, $author);
            $this->following->follow($fan, $author);
        }
        $this->following->follow($other, $this->authors[2]); // the third author is a celebrity
    }

    public function test_posts_fan_out_and_trimming_between_pages(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->publisher->publish($this->authors[$i % 3], "{$i}");
            $i % 4 === 0 && $this->fanOut->work(); // leaves many jobs unfinished
        }
        $expected = $this->plainFeed($this->reader);
        $n = 0;
        $seen = $this->scroll($this->reader, 3, function () use (&$n): void {
            $this->publisher->publish($this->authors[$n++ % 3], 'new');
            $this->fanOut->work();
            $this->fanOut->work();
            $n === 3 && $this->feeds->sleep($this->reader);
            $n === 5 && $this->feeds->wake($this->reader);
        });

        $this->assertGreaterThan(5, $n);
        $this->assertSame($expected, $seen);
    }

    public function test_an_unfollow_and_a_delete_between_pages_take_effect_on_the_next_page(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->publisher->publish($this->authors[$i % 3], "{$i}");
        }
        $this->drain();
        $all = $this->plainFeed($this->reader);
        $n = 0;
        $seen = $this->scroll($this->reader, 3, function () use (&$n, $all): void {
            if (++$n === 1) {
                $this->following->unfollow($this->reader, $this->authors[0]);
                $this->publisher->delete($all[4]);
            }
        });

        $rest = array_filter($this->plainFeed($this->reader), fn (int $id): bool => $id < $all[2]);
        $this->assertSame([...array_slice($all, 0, 3), ...array_values($rest)], $seen);
    }

    /** Real processes post and push while this one scrolls, until they are done. */
    public function test_scrolling_and_polling_while_others_post(): void
    {
        $publishers = array_map(
            fn (int $author): Worker => $this->worker([['publishMany', [$author, 40]]], ['pauses' => 'INTO posts']),
            $this->authors,
        );
        $workers = [$this->worker([['workForever', []]]), $this->worker([['workForever', []]])];
        $polled = [];
        $scrolls = 0;
        do {
            $finished = array_filter($publishers, fn (Worker $worker): bool => ! $worker->hasFinished()) === [];

            // Scrolls to the end. Everything up to the first post seen must be there, once.
            $seen = $this->scroll($this->reader, 7);
            $first = $seen[0] ?? 0;
            $this->assertSame(array_values(array_filter($this->plainFeed($this->reader), fn (int $id): bool => $id <= $first)), $seen);

            // A client that only looks for news stops at the newest post it knows. It must not miss any either.
            $news = [];
            $before = null;
            do {
                $page = $this->home->page($this->reader, $before, 5);
                $new = array_filter(array_column($page->items, 'id'), fn (int $id): bool => $id > ($polled[0] ?? 0));
                array_push($news, ...$new);
                $before = $page->next;
            } while ($before !== null && count($new) === count($page->items));
            array_unshift($polled, ...$news);
            $scrolls++;
        } while (! $finished);
        $this->waitFor(fn (): bool => DB::table('fanout_jobs')->doesntExist(), 'the fan-out');
        array_map(fn (Worker $worker) => $worker->kill(), $workers);
        array_map(fn (Worker $worker) => $worker->results(), $publishers);

        $this->assertGreaterThan(1, $scrolls);
        $this->assertCount(120, $polled);
        $this->assertSame($this->plainFeed($this->reader), $polled);
        $this->assertFeedsAreRight(7);
    }
}
