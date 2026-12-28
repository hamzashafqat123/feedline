<?php

declare(strict_types=1);

namespace App\Feed;

/** @phpstan-type Item array{id: int, author_id: int, author: string, body: string, created_at: string, source: string} */
final readonly class Page
{
    public function __construct(
        /** @var list<Item> newest first */
        public array $items,
        /** Give this as $before to get the next page. Null at the end of the feed. */
        public ?int $next,
        /** The feed is not stored, or nobody has noted for an hour that it is being read: call StoredFeeds::wake(). */
        public bool $wake,
    ) {}
}
