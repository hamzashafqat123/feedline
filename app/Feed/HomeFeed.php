<?php

declare(strict_types=1);

namespace App\Feed;

use Illuminate\Database\ConnectionInterface;

/**
 * Reads one page of a feed, newest first. The answer is always the same as that of a plain query over follows and
 * posts, whatever the workers have done or not done. It comes from three places:
 *
 *   stored  above the floor, entries that fan-out has written
 *   merged  above the floor, posts that are not (or not yet) stored for every follower
 *   older   at and below the floor, a plain query. It runs only if the other two do not fill the page
 *
 * All of it is one statement, so everything is read from one snapshot.
 */
final readonly class HomeFeed
{
    private const SQL = <<<'SQL'
        WITH me AS MATERIALIZED (
            SELECT floor, NOT awake OR floor IS NULL OR last_read_at < now() - interval '1 hour' AS wake
            FROM feeds WHERE user_id = :user
        ), stored AS (
            SELECT e.post_id AS id, 'stored' AS source
            FROM feed_entries e
            JOIN follows f ON f.follower_id = e.user_id AND f.author_id = e.author_id
            JOIN posts p ON p.id = e.post_id AND p.deleted_at IS NULL
            WHERE e.user_id = :user AND e.post_id > (SELECT floor FROM me) AND e.post_id < :before
            ORDER BY e.post_id DESC LIMIT :limit
        ), merged AS (
            SELECT p.id, 'merged' AS source
            FROM follows f
            CROSS JOIN LATERAL (
                SELECT id FROM posts
                WHERE author_id = f.author_id AND NOT pushed AND deleted_at IS NULL
                  AND id > (SELECT floor FROM me) AND id < :before
                ORDER BY id DESC LIMIT :limit
            ) p
            WHERE f.follower_id = :user
            ORDER BY p.id DESC LIMIT :limit
        ), recent AS MATERIALIZED (
            -- A post in the middle of its fan-out can be in both. It is one post.
            SELECT id, max(source) AS source FROM (SELECT * FROM stored UNION ALL SELECT * FROM merged) both_parts
            GROUP BY id ORDER BY id DESC LIMIT :limit
        ), older AS (
            SELECT p.id, 'older' AS source
            FROM follows f
            CROSS JOIN LATERAL (
                SELECT id FROM posts
                WHERE author_id = f.author_id AND deleted_at IS NULL
                  AND id <= (SELECT coalesce(floor, 9223372036854775807) FROM me) AND id < :before
                ORDER BY id DESC LIMIT :limit
            ) p
            WHERE f.follower_id = :user
              AND (SELECT coalesce(floor, 1) FROM me) > 0
              AND (SELECT count(*) FROM recent) < :limit
            ORDER BY p.id DESC LIMIT :limit
        ), page AS (
            SELECT * FROM recent UNION ALL SELECT * FROM older ORDER BY id DESC LIMIT :limit
        )
        SELECT me.wake, item.*
        FROM me LEFT JOIN (
            SELECT page.id, page.source, p.author_id, u.name AS author, p.body, p.created_at
            FROM page JOIN posts p ON p.id = page.id JOIN users u ON u.id = p.author_id
        ) item ON true
        ORDER BY item.id DESC
        SQL;

    public function __construct(private ConnectionInterface $db) {}

    /** @param  ?int  $before  only posts below this place, for the pages after the first */
    public function page(int $user, ?int $before = null, int $limit = 20): Page
    {
        // One more than asked for, to know whether there is a next page.
        $rows = $this->db->select(self::SQL, ['user' => $user, 'before' => $before ?? PHP_INT_MAX, 'limit' => $limit + 1]);
        $rows === [] && throw Refusal::unknownUser($user);

        $items = [];
        foreach ($rows as $row) {
            if ($row->id !== null && count($items) < $limit) {
                $items[] = [
                    'id' => $row->id, 'author_id' => $row->author_id, 'author' => $row->author,
                    'body' => $row->body, 'created_at' => $row->created_at, 'source' => $row->source,
                ];
            }
        }

        return new Page($items, count($rows) > $limit ? $items[$limit - 1]['id'] : null, $rows[0]->wake);
    }
}
