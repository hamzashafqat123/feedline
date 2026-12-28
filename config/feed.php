<?php

return [
    'celebrity_followers' => (int) env('FEED_CELEBRITY_FOLLOWERS', 10_000),
    'batch' => (int) env('FEED_BATCH', 500),
    'stored' => (int) env('FEED_STORED', 400),
    'trim_every' => (int) env('FEED_TRIM_EVERY', 32),
];
