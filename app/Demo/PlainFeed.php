<?php

declare(strict_types=1);

namespace App\Demo;

use Illuminate\Database\ConnectionInterface;

/** A feed without any stored part: the newest ids of each followed author, sorted. For comparison only. */
final readonly class PlainFeed
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return list<int> post ids */
    public function page(int $user, int $limit = 20): array
    {
        return array_column($this->db->select(<<<'SQL'
            WITH page AS (
                SELECT p.id FROM follows f
                CROSS JOIN LATERAL (
                    SELECT id FROM posts WHERE author_id = f.author_id AND deleted_at IS NULL ORDER BY id DESC LIMIT :limit
                ) p
                WHERE f.follower_id = :user
                ORDER BY p.id DESC LIMIT :limit
            )
            SELECT p.id, p.author_id, u.name AS author, p.body, p.created_at
            FROM page JOIN posts p ON p.id = page.id JOIN users u ON u.id = p.author_id
            ORDER BY p.id DESC
            SQL, ['user' => $user, 'limit' => $limit]), 'id');
    }
}
