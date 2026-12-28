<?php

declare(strict_types=1);

namespace App\Feed;

use Illuminate\Database\ConnectionInterface;

/**
 * The stored part of each feed. One rule holds after every commit:
 *
 *   if a user follows an author, and a post of that author is marked as pushed and is above the user's floor,
 *   then the user has an entry for it.
 *
 * Extra entries do no harm. A floor may be raised at any time, because that promises less.
 * Only wake() lowers one, and it fills the feed first.
 */
final readonly class StoredFeeds
{
    /** Posts that a new entry is needed for. A pending job may have passed this user already. */
    private const PUSHED_OR_PENDING = 'deleted_at IS NULL AND (pushed OR EXISTS (SELECT 1 FROM fanout_jobs j WHERE j.post_id = posts.id))';

    public function __construct(private ConnectionInterface $db, private Settings $settings) {}

    /** Must come before anything is read about the feed, so that the next statement sees the last change. */
    public function lock(int $user): void
    {
        $this->db->selectOne('SELECT user_id FROM feeds WHERE user_id = ? FOR UPDATE', [$user]) ?? throw Refusal::unknownUser($user);
    }

    /** Stores the older posts of an author who was just followed. The caller has locked the author and the feed. */
    public function backfill(int $user, int $author): void
    {
        // One more than a feed keeps. If the author has even more, trim() raises the floor above the missing ones.
        $this->db->affectingStatement('
            INSERT INTO feed_entries (user_id, post_id, author_id)
            SELECT f.user_id, p.id, :author::bigint
            FROM feeds f
            CROSS JOIN LATERAL (
                SELECT id FROM posts
                WHERE author_id = :author AND id > f.floor AND '.self::PUSHED_OR_PENDING.'
                ORDER BY id DESC LIMIT :most
            ) p
            WHERE f.user_id = :user
            ON CONFLICT DO NOTHING', ['user' => $user, 'author' => $author, 'most' => $this->settings->stored + 1]);
        $this->trim([$user]);
    }

    /**
     * Keeps the newest entries and moves the floor up to the newest one that is dropped.
     * Skips feeds that somebody else is working on; there will be a next time.
     *
     * @param  list<int>  $users
     */
    public function trim(array $users): void
    {
        if ($users === []) {
            return;
        }
        // A feed without a floor is not complete, so it must not get one here. PostgreSQL checks that on the locked row,
        // so it also holds for a feed that is put to sleep at this moment.
        $this->db->affectingStatement(<<<'SQL'
            WITH free AS MATERIALIZED (
                SELECT user_id FROM feeds WHERE user_id = ANY(:users::bigint[]) AND floor IS NOT NULL
                ORDER BY user_id FOR UPDATE SKIP LOCKED
            ), raised AS (
                UPDATE feeds SET floor = greatest(feeds.floor, cut.post_id)
                FROM free CROSS JOIN LATERAL (
                    SELECT e.post_id FROM feed_entries e WHERE e.user_id = free.user_id
                    ORDER BY e.post_id DESC OFFSET :stored LIMIT 1
                ) cut
                WHERE feeds.user_id = free.user_id
                RETURNING feeds.user_id, feeds.floor
            )
            DELETE FROM feed_entries e USING raised WHERE e.user_id = raised.user_id AND e.post_id <= raised.floor
            SQL, ['users' => '{'.implode(',', $users).'}', 'stored' => $this->settings->stored]);
    }

    /** Fan-out skips this user from now on, and reads use a plain query. */
    public function sleep(int $user): void
    {
        $this->db->transaction(function () use ($user): void {
            $this->lock($user);
            $this->db->update('UPDATE feeds SET awake = false, floor = NULL WHERE user_id = ?', [$user]);
            $this->db->delete('DELETE FROM feed_entries WHERE user_id = ?', [$user]);
        });
    }

    /** Puts everybody to sleep who has not read for so long, and returns how many that were. */
    public function sleepUnreadFor(int $days): int
    {
        $users = $this->db->select('SELECT user_id FROM feeds WHERE awake AND last_read_at < now() - make_interval(days => ?) ORDER BY user_id', [$days]);
        foreach ($users as $row) {
            $this->sleep($row->user_id);
        }

        return count($users);
    }

    /** Notes that the user is reading, and stores the feed again if it is not. */
    public function wake(int $user): void
    {
        // Two transactions, and the order matters. Once the first has committed, fan-out of every later post includes
        // this user. All earlier posts are visible to the second one. With one transaction, a post in between is lost.
        $this->db->update('UPDATE feeds SET awake = true, last_read_at = now() WHERE user_id = ?', [$user]);

        $this->db->transaction(function () use ($user): void {
            $this->lock($user);
            if ($this->db->scalar('SELECT 1 FROM feeds WHERE user_id = ? AND awake AND floor IS NULL', [$user]) === null) {
                return; // it was stored already, by another request perhaps
            }
            $this->db->affectingStatement('
                INSERT INTO feed_entries (user_id, post_id, author_id)
                SELECT f.follower_id, p.id, f.author_id
                FROM follows f
                CROSS JOIN LATERAL (
                    SELECT id FROM posts WHERE author_id = f.author_id AND '.self::PUSHED_OR_PENDING.' ORDER BY id DESC LIMIT :most
                ) p
                WHERE f.follower_id = :user
                ORDER BY p.id DESC LIMIT :most
                ON CONFLICT DO NOTHING', ['user' => $user, 'most' => $this->settings->stored + 1]);
            $this->db->update('UPDATE feeds SET floor = 0 WHERE user_id = ?', [$user]);
            $this->trim([$user]);
        });
    }
}
