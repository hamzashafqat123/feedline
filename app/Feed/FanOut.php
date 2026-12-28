<?php

declare(strict_types=1);

namespace App\Feed;

use Illuminate\Database\ConnectionInterface;

/** What a queue worker does: takes the oldest job that is free, and serves one batch of followers. */
final readonly class FanOut
{
    public function __construct(private ConnectionInterface $db, private Settings $settings, private StoredFeeds $feeds) {}

    /**
     * One transaction: the entries, the progress and the end of the job commit together.
     * If the process dies, PostgreSQL rolls the batch back and frees the job at once.
     *
     * @return ?Batch null if no job is free
     */
    public function work(): ?Batch
    {
        return $this->db->transaction(function (): ?Batch {
            $job = $this->db->selectOne(<<<'SQL'
                SELECT j.post_id, j.last_follower, p.author_id, p.deleted_at IS NOT NULL AS deleted, u.followers
                FROM fanout_jobs j JOIN posts p ON p.id = j.post_id JOIN users u ON u.id = p.author_id
                ORDER BY j.post_id LIMIT 1
                FOR UPDATE OF j SKIP LOCKED
                SQL);
            if ($job === null) {
                return null;
            }
            if ($job->deleted || $job->followers >= $this->settings->celebrityFollowers) {
                // Never marked as pushed, so readers go on merging it. Entries that exist already do no harm.
                $this->db->delete('DELETE FROM fanout_jobs WHERE post_id = ?', [$job->post_id]);

                return new Batch($job->post_id, 0, 0, true);
            }

            [$served, $last, $written] = $this->push($job->post_id, $job->author_id, $job->last_follower);
            $done = $served < $this->settings->batch;
            if ($done) {
                // From this commit on, readers trust the stored entries.
                $this->db->update('UPDATE posts SET pushed = true WHERE id = ?', [$job->post_id]);
                $this->db->delete('DELETE FROM fanout_jobs WHERE post_id = ?', [$job->post_id]);
            } else {
                $this->db->update('UPDATE fanout_jobs SET last_follower = ? WHERE post_id = ?', [$last, $job->post_id]);
            }

            return new Batch($job->post_id, $served, $written, $done);
        });
    }

    /**
     * Stores a post for the next followers after the given one. Doing it twice changes nothing.
     *
     * @return array{int, int, int} followers looked at, the last of them, entries written
     */
    public function push(int $post, int $author, int $after): array
    {
        $result = $this->db->selectOne(<<<'SQL'
            WITH batch AS MATERIALIZED (
                SELECT follower_id FROM follows WHERE author_id = :author AND follower_id > :after
                ORDER BY follower_id LIMIT :batch
            ), written AS (
                INSERT INTO feed_entries (user_id, post_id, author_id)
                SELECT f.user_id, :post::bigint, :author::bigint
                FROM batch JOIN feeds f ON f.user_id = batch.follower_id
                WHERE f.awake AND (f.floor IS NULL OR f.floor < :post::bigint)
                ORDER BY f.user_id
                ON CONFLICT DO NOTHING
                RETURNING user_id
            )
            SELECT (SELECT count(*) FROM batch) AS served,
                   (SELECT max(follower_id) FROM batch) AS last,
                   count(*) AS written,
                   coalesce(json_agg(user_id) FILTER (WHERE random() * :every::int < 1), '[]') AS to_trim
            FROM written
            SQL, ['post' => $post, 'author' => $author, 'after' => $after, 'batch' => $this->settings->batch, 'every' => $this->settings->trimEvery]);
        $this->feeds->trim(json_decode($result->to_trim, true, flags: JSON_THROW_ON_ERROR));

        return [$result->served, $result->last ?? $after, $result->written];
    }
}
