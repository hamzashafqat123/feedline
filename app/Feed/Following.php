<?php

declare(strict_types=1);

namespace App\Feed;

use Illuminate\Database\ConnectionInterface;

/** Follow and unfollow. Both lock the author first and the feed second. */
final readonly class Following
{
    public function __construct(private ConnectionInterface $db, private StoredFeeds $feeds) {}

    /** @return bool false if nothing changed */
    public function follow(int $follower, int $author): bool
    {
        return $this->change($follower, $author, function () use ($follower, $author): bool {
            if ($this->db->affectingStatement('INSERT INTO follows (follower_id, author_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$follower, $author]) === 0) {
                return false;
            }
            $this->db->update('UPDATE users SET followers = followers + 1 WHERE id = ?', [$author]);
            $this->feeds->backfill($follower, $author);

            return true;
        });
    }

    /**
     * Readers check follows, so the posts are hidden with this commit. Removing the entries only frees space.
     *
     * @return bool false if nothing changed
     */
    public function unfollow(int $follower, int $author): bool
    {
        return $this->change($follower, $author, function () use ($follower, $author): bool {
            if ($this->db->delete('DELETE FROM follows WHERE follower_id = ? AND author_id = ?', [$follower, $author]) === 0) {
                return false;
            }
            $this->db->update('UPDATE users SET followers = followers - 1 WHERE id = ?', [$author]);
            $this->db->delete('DELETE FROM feed_entries WHERE user_id = ? AND author_id = ?', [$follower, $author]);

            return true;
        });
    }

    /** @param  \Closure(): bool  $change */
    private function change(int $follower, int $author, \Closure $change): bool
    {
        $follower === $author && throw Refusal::selfFollow();

        return $this->db->transaction(function () use ($follower, $author, $change): bool {
            $this->db->scalar('SELECT id FROM users WHERE id = ? FOR NO KEY UPDATE', [$author]) ?? throw Refusal::unknownUser($author);
            $this->feeds->lock($follower);

            return $change();
        });
    }
}
