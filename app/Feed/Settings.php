<?php

declare(strict_types=1);

namespace App\Feed;

final readonly class Settings
{
    public function __construct(
        /** An author with this many followers is a celebrity: new posts are not pushed. */
        public int $celebrityFollowers = 10_000,
        /** How many followers a worker serves in one transaction. */
        public int $batch = 500,
        /** How many posts the stored part of a feed keeps. Older ones come from a query. */
        public int $stored = 400,
        /** On average, a feed is trimmed once in this many inserts. */
        public int $trimEvery = 32,
    ) {}
}
