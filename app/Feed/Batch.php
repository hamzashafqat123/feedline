<?php

declare(strict_types=1);

namespace App\Feed;

/** What one step of a worker did. */
final readonly class Batch
{
    public function __construct(
        public int $post,
        public int $followers,
        public int $written,
        public bool $done,
    ) {}
}
