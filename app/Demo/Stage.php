<?php

declare(strict_types=1);

namespace App\Demo;

use App\Feed\FanOut;
use App\Feed\Following;
use App\Feed\HomeFeed;
use App\Feed\Settings;
use App\Feed\StoredFeeds;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use PDOException;
use stdClass;

/** Everything behind the demo page: the people in it, a slow worker that can be killed, and the comparison. */
final readonly class Stage
{
    private const FANS = 5_000;

    private const ORDINARY = 'Ines';

    private const CELEBRITY = 'Nova';

    /** Name, how many of the background authors they follow, and which of the two main authors. */
    private const READERS = [['Mia', 400, [self::ORDINARY, self::CELEBRITY]], ['Tom', 40, [self::ORDINARY]], ['Lea', 5, [self::CELEBRITY]]];

    public function __construct(
        private Connection $db,
        private Settings $settings,
        private FanOut $fanOut,
        private Following $following,
        private HomeFeed $home,
        private PlainFeed $plain,
        private StoredFeeds $stored,
    ) {}

    /** @return bool false if the data is there already */
    public function seed(): bool
    {
        if ($this->db->scalar('SELECT count(*) FROM users') > 0) {
            return false;
        }
        $this->db->transaction(function (): void {
            $add = fn (string $name): bool => $this->db->insert('INSERT INTO users (name) VALUES (?)', [$name]);
            array_map($add, [self::ORDINARY, self::CELEBRITY]);
            $this->db->unprepared("
                INSERT INTO users (name) SELECT 'Author ' || n FROM generate_series(1, 400) n;
                INSERT INTO users (name) SELECT 'Fan ' || n FROM generate_series(1, ".self::FANS.") n;
                -- Nobody follows anybody yet, so these posts have reached all followers.
                INSERT INTO posts (author_id, body, created_at, pushed)
                SELECT id, 'Note ' || n || ' from ' || lower(name), now() - (21 - n) * interval '3 hours' + random() * interval '3 hours', true
                FROM users CROSS JOIN generate_series(1, 20) n WHERE name LIKE 'Author %' ORDER BY n, random();
                INSERT INTO follows (follower_id, author_id)
                SELECT f.id, a.id FROM users f JOIN users a ON a.name = 'Nova' OR (a.name = 'Ines' AND f.id % 5 < 2) WHERE f.name LIKE 'Fan %';
                UPDATE users SET followers = (SELECT count(*) FROM follows WHERE author_id = users.id) WHERE name IN ('Ines', 'Nova');
            ");
            // Fan-out goes by user id. The readers are last, so the page shows their feeds before the post is stored.
            array_map($add, array_column(self::READERS, 0));
            $this->db->statement('INSERT INTO feeds (user_id) SELECT id FROM users ORDER BY id');
        });
        foreach (self::READERS as [$name, $authors, $main]) {
            $reader = $this->idOf($name);
            foreach ($main as $author) {
                $this->following->follow($reader, $this->idOf($author));
            }
            foreach (range(1, $authors) as $n) {
                $this->following->follow($reader, $this->idOf("Author {$n}"));
            }
        }
        $this->db->unprepared('VACUUM ANALYZE users, follows, posts, feeds, feed_entries');

        return true;
    }

    /** @return array<string, mixed> */
    public function state(int $reader): array
    {
        $authors = $this->db->select('SELECT id, name, followers FROM users WHERE name IN (?, ?) ORDER BY name', [self::ORDINARY, self::CELEBRITY]);
        $post = $this->db->selectOne(<<<'SQL'
            SELECT p.id, u.name AS author, u.followers, p.pushed, j.post_id IS NOT NULL AS pending,
                   (SELECT count(*) FROM follows f WHERE f.author_id = p.author_id AND f.follower_id <= j.last_follower) AS reached,
                   (SELECT count(*) FROM fanout_jobs) AS jobs
            FROM posts p JOIN users u ON u.id = p.author_id LEFT JOIN fanout_jobs j ON j.post_id = p.id
            WHERE u.name IN (?, ?) AND p.deleted_at IS NULL
            ORDER BY j.post_id NULLS LAST, p.id DESC LIMIT 1
            SQL, [self::ORDINARY, self::CELEBRITY]);
        $worker = $this->db->selectOne('SELECT kill, killed_post, killed_batch FROM demo_worker');

        return [
            'readers' => $this->db->select('SELECT id, name FROM users WHERE name IN (?, ?, ?) ORDER BY id', array_column(self::READERS, 0)),
            'authors' => array_map(fn (stdClass $author): array => [
                'id' => $author->id, 'name' => $author->name, 'followers' => $author->followers,
                'celebrity' => $author->followers >= $this->settings->celebrityFollowers,
                'followed' => $this->db->scalar('SELECT 1 FROM follows WHERE follower_id = ? AND author_id = ?', [$reader, $author->id]) !== null,
            ], $authors),
            'batch' => $this->settings->batch,
            'post' => $post === null ? null : [
                'id' => $post->id, 'author' => $post->author, 'followers' => $post->followers, 'jobs' => $post->jobs,
                'delivery' => $post->pushed ? 'pushed' : ($post->pending ? 'pushing' : 'merged'),
                'reached' => $post->pushed ? $post->followers : $post->reached,
                'killed_batch' => $worker?->killed_post === $post->id ? $worker->killed_batch : null,
            ],
            'killing' => $worker?->kill,
        ];
    }

    /** @return array{same: bool, authors: int, stored_ms: float, plain_ms: float} */
    public function compare(int $reader): array
    {
        if ($this->home->page($reader)->wake) {
            $this->stored->wake($reader);
        }
        $times = ['feed' => [], 'plain' => []];
        for ($round = 0; $round < 15; $round++) {
            foreach (['feed' => fn () => $this->home->page($reader), 'plain' => fn () => $this->plain->page($reader)] as $name => $read) {
                $start = hrtime(true);
                $read();
                $times[$name][] = (hrtime(true) - $start) / 1e6;
            }
        }
        sort($times['feed']);
        sort($times['plain']);

        return [
            'same' => $this->db->transaction(function () use ($reader): bool {
                $this->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

                return array_column($this->home->page($reader)->items, 'id') === $this->plain->page($reader);
            }),
            'authors' => $this->db->scalar('SELECT count(*) FROM follows WHERE follower_id = ?', [$reader]),
            'stored_ms' => round($times['feed'][7], 1),
            'plain_ms' => round($times['plain'][7], 1),
        ];
    }

    public function orderKill(): void
    {
        $this->db->update('UPDATE demo_worker SET kill = true');
    }

    /** The real worker, slowed down so that people can watch, and with a way to die in the middle of a transaction. */
    public function work(Connection $outside): never
    {
        $this->db->listen(function (QueryExecuted $query) use ($outside): void {
            if ($query->connection === $this->db && str_contains($query->sql, 'INTO feed_entries')) {
                [$author, $after] = [$query->bindings['author'], $query->bindings['after']];
                // On a second connection, because the transaction of the first is about to be rolled back.
                $die = $outside->update(<<<'SQL'
                    UPDATE demo_worker SET kill = false, killed_post = ?,
                        killed_batch = (SELECT count(*) FROM follows WHERE author_id = ? AND follower_id <= ?) / ?
                    WHERE kill
                    SQL, [$query->bindings['post'], $author, $after, $this->settings->batch]);
                if ($die === 1) {
                    $this->killThisProcess();
                }
            }
        });
        while (true) {
            try {
                usleep($this->fanOut->work() === null ? 100_000 : 200_000);
            } catch (PDOException $e) {
                report($e); // the database may be restarting
                sleep(1);
            }
        }
    }

    /** No shutdown functions, no destructors, no goodbye to PostgreSQL. */
    private function killThisProcess(): never
    {
        PHP_OS_FAMILY === 'Windows' ? exec('taskkill /F /PID '.getmypid()) : posix_kill((int) getmypid(), 9);
        sleep(10);
        exit(1);
    }

    private function idOf(string $name): int
    {
        return $this->db->scalar('SELECT id FROM users WHERE name = ?', [$name]);
    }
}
