<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Feed\Following;
use App\Feed\HomeFeed;
use App\Feed\Publisher;
use App\Feed\Refusal;
use App\Feed\StoredFeeds;
use Illuminate\Database\Connection;
use RuntimeException;

/** Does random things together with others, and checks in between that feeds are right at that very moment. */
final readonly class RandomUser
{
    public function __construct(
        private Connection $db,
        private HomeFeed $home,
        private Publisher $publisher,
        private Following $following,
        private StoredFeeds $feeds,
    ) {}

    /**
     * @param  non-empty-list<int>  $users
     * @return array<string, int> how often each thing was done
     */
    public function run(int $seed, int $operations, array $users): array
    {
        mt_srand($seed);
        $counts = [];
        $anyone = fn (): int => $users[mt_rand(0, count($users) - 1)];
        for ($i = 0; $i < $operations; $i++) {
            $operation = ['publish', 'publish', 'publish', 'follow', 'follow', 'unfollow', 'delete', 'sleep', 'wake', 'read', 'read', 'read'][mt_rand(0, 11)];
            $counts[$operation] = ($counts[$operation] ?? 0) + 1;
            // Half of everything is about the first three users, so that processes meet.
            $user = mt_rand(0, 1) === 0 ? $users[mt_rand(0, 2)] : $anyone();
            $other = mt_rand(0, 1) === 0 ? $users[mt_rand(0, 2)] : $anyone();
            if ($user === $other) {
                continue;
            }
            match ($operation) {
                'publish' => $this->publisher->publish($user, "{$seed}-{$i}"),
                'follow' => $this->following->follow($user, $other),
                'unfollow' => $this->following->unfollow($user, $other),
                'delete' => $this->deleteOne(),
                'sleep' => $this->feeds->sleep($user),
                'wake' => $this->feeds->wake($user),
                'read' => $this->compare($user),
            };
        }

        return $counts;
    }

    private function deleteOne(): void
    {
        $posts = $this->db->select('SELECT id FROM posts WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 8');
        if ($posts !== []) {
            try {
                $this->publisher->delete($posts[mt_rand(0, count($posts) - 1)]->id);
            } catch (Refusal) {
                // Somebody else deleted it first.
            }
        }
    }

    /** Both queries see the same snapshot, so they must agree, whatever the others are doing. */
    private function compare(int $user): void
    {
        $this->db->statement('BEGIN ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        try {
            $before = null;
            $feed = [];
            do {
                $page = $this->home->page($user, $before, 7);
                array_push($feed, ...array_column($page->items, 'id'));
                $before = $page->next;
            } while ($before !== null);
            $plain = array_column($this->db->select('
                SELECT id FROM posts WHERE deleted_at IS NULL
                AND author_id IN (SELECT author_id FROM follows WHERE follower_id = ?) ORDER BY id DESC', [$user]), 'id');
        } finally {
            $this->db->statement('COMMIT');
        }
        if ($feed !== $plain) {
            throw new RuntimeException("Wrong feed for user {$user}: ".json_encode(['feed' => $feed, 'plain query' => $plain]));
        }
    }
}
