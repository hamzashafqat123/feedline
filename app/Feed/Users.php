<?php

declare(strict_types=1);

namespace App\Feed;

use Illuminate\Database\ConnectionInterface;

final readonly class Users
{
    public function __construct(private ConnectionInterface $db) {}

    /** A new user follows nobody, so the empty stored feed is complete from the start. */
    public function add(string $name): int
    {
        return $this->db->scalar(<<<'SQL'
            WITH added AS (INSERT INTO users (name) VALUES (?) RETURNING id),
                 feed AS (INSERT INTO feeds (user_id) SELECT id FROM added)
            SELECT id FROM added
            SQL, [$name]);
    }
}
