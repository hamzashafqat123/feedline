<?php

declare(strict_types=1);

namespace App\Feed;

use Illuminate\Database\ConnectionInterface;

/** Saves posts, each with its place in the order and, for ordinary authors, its fan-out job. */
final readonly class Publisher
{
    /** Any fixed number, as long as nothing else in this database uses it. */
    private const ORDER_LOCK = 8304;

    public function __construct(private ConnectionInterface $db, private Settings $settings) {}

    /** @return int the id of the post, which is also its place in every feed */
    public function publish(int $author, string $body): int
    {
        return $this->db->transaction(function () use ($author, $body): int {
            // A follow locks this row too. So it either sees this post when it backfills,
            // or it has committed before the post exists, and fan-out finds the new follower.
            $followers = $this->db->scalar('SELECT followers FROM users WHERE id = ? FOR SHARE', [$author])
                ?? throw Refusal::unknownUser($author);

            // One post at a time from here to the commit. Ids then become visible in ascending order,
            // and no post can appear below one that a reader has already seen.
            $this->db->select('SELECT pg_advisory_xact_lock(?)', [self::ORDER_LOCK]);

            return $this->db->scalar(<<<'SQL'
                WITH post AS (
                    INSERT INTO posts (author_id, body) VALUES (:author, :body) RETURNING id
                ), job AS (
                    INSERT INTO fanout_jobs (post_id) SELECT id FROM post WHERE :followers::bigint < :celebrity::bigint
                )
                SELECT id FROM post
                SQL, ['author' => $author, 'body' => $body, 'followers' => $followers, 'celebrity' => $this->settings->celebrityFollowers]);
        });
    }

    /** Readers check every post they show, so it is gone from all feeds with this commit. */
    public function delete(int $post): void
    {
        $deleted = $this->db->update("UPDATE posts SET deleted_at = clock_timestamp(), body = '' WHERE id = ? AND deleted_at IS NULL", [$post]);
        $deleted === 1 || throw Refusal::unknownPost($post);
    }
}
