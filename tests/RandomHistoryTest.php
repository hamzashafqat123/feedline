<?php

declare(strict_types=1);

namespace Tests;

use App\Feed\Settings;
use Illuminate\Support\Facades\DB;

/** Random histories against a model that knows nothing about pushing, floors or jobs. It is two PHP arrays. */
final class RandomHistoryTest extends TestCase
{
    private const STEPS = 90;

    /** @var array<int, array<int, true>> the authors that each user follows */
    private array $follows = [];

    /** @var array<int, int> the author of each post that was not deleted */
    private array $posts = [];

    /** @var array<string, int> how often each interesting thing happened, to prove that the test is not empty */
    private array $seen = [];

    public function test_a_feed_is_what_the_model_says(): void
    {
        foreach (range(1, (int) (getenv('TEST_HISTORIES') ?: 60)) as $seed) {
            DB::statement('TRUNCATE feed_entries, feeds, fanout_jobs, posts, follows, users');
            try {
                $this->runHistory($seed);
            } catch (\Throwable $e) {
                throw new \RuntimeException("Seed {$seed}: {$e->getMessage()}", previous: $e);
            }
        }
        $wanted = ['stored', 'merged', 'older', 'stored and to be merged', 'killed worker', 'repeated job', 'stale batch', 'celebrity job dropped'];
        $this->assertSame([], array_diff($wanted, array_keys($this->seen)), 'Things that never happened');
    }

    private function runHistory(int $seed): void
    {
        mt_srand($seed);
        $users = $this->addUsers(6);
        $this->follows = array_fill_keys($users, []);
        $this->posts = [];
        $published = [];

        for ($step = 0; $step < self::STEPS; $step++) {
            // Small numbers, so that every limit is reached often. The threshold moves, so authors cross it both ways.
            $this->useSettings(new Settings(celebrityFollowers: [2, 3, 4, 100][mt_rand(0, 3)], batch: mt_rand(1, 3), stored: 4, trimEvery: mt_rand(1, 3)));
            $user = $users[mt_rand(0, 5)];
            $author = $users[mt_rand(0, 5)];
            $old = $published === [] ? null : $published[mt_rand(max(0, count($published) - 8), count($published) - 1)];
            $roll = mt_rand(1, 100);
            if ($roll <= 30) {
                $post = $this->publisher->publish($author, "{$step}");
                $this->posts[$post] = $author;
                $published[] = [$post, $author];
            } elseif ($roll <= 45 && $user !== $author) {
                $this->assertSame(! isset($this->follows[$user][$author]), $this->following->follow($user, $author));
                $this->follows[$user][$author] = true;
            } elseif ($roll <= 52 && $user !== $author) {
                $this->assertSame(isset($this->follows[$user][$author]), $this->following->unfollow($user, $author));
                unset($this->follows[$user][$author]);
            } elseif ($roll <= 57 && $old !== null && isset($this->posts[$old[0]])) {
                $this->publisher->delete($old[0]);
                unset($this->posts[$old[0]]);
            } elseif ($roll <= 82) {
                $batch = $this->fanOut->work();
                if ($batch !== null && $batch->done && isset($this->posts[$batch->post]) && ! DB::table('posts')->where('id', $batch->post)->value('pushed')) {
                    $this->note('celebrity job dropped');
                }
            } elseif ($roll <= 86) {
                $this->workerDies();
            } elseif ($roll <= 90 && $old !== null) {
                // The job is delivered again, from the start.
                DB::insert('INSERT INTO fanout_jobs (post_id) VALUES (?) ON CONFLICT (post_id) DO UPDATE SET last_follower = 0', [$old[0]]);
                $this->note('repeated job');
            } elseif ($roll <= 94 && $old !== null) {
                // A batch that was thought lost arrives after all.
                $this->fanOut->push($old[0], $old[1], $users[mt_rand(0, 5)] - mt_rand(0, 1));
                $this->note('stale batch');
            } elseif ($roll <= 96) {
                $this->feeds->sleep($user);
            } else {
                $this->feeds->wake($user);
            }

            $this->compareWithModel($user);
            $this->compareWithModel($author);
            $this->assertStoredFeedsAreComplete();
        }
        $this->drain();
        array_map($this->compareWithModel(...), $users);
        $this->assertStoredFeedsAreComplete();
    }

    private function compareWithModel(int $user): void
    {
        $expected = array_keys(array_filter($this->posts, fn (int $author): bool => isset($this->follows[$user][$author])));
        rsort($expected);

        $items = $this->scrollItems($user, mt_rand(1, 6));
        $this->assertSame($expected, array_column($items, 'id'));
        foreach ($items as $item) {
            $this->assertSame($this->posts[$item['id']], $item['author_id']);
            $this->note($item['source']);
        }
        if (DB::scalar('SELECT 1 FROM feed_entries e JOIN posts p ON p.id = e.post_id AND NOT p.pushed WHERE e.user_id = ? LIMIT 1', [$user]) !== null) {
            $this->note('stored and to be merged');
        }
    }

    private function workerDies(): void
    {
        DB::beginTransaction();
        $this->fanOut->work() === null || $this->note('killed worker');
        DB::rollBack();
    }

    private function note(string $what): void
    {
        $this->seen[$what] = ($this->seen[$what] ?? 0) + 1;
    }
}
