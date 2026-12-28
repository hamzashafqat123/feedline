<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Feed\HomeFeed;
use App\Feed\StoredFeeds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class FeedController
{
    public function __construct(private HomeFeed $feed, private StoredFeeds $stored) {}

    /**
     * A page of the home feed, newest first
     *
     * For the next page, send `next` as `before`. New posts never move into the pages below a cursor.
     */
    public function __invoke(Request $request, int $user): JsonResponse
    {
        $request->validate(['before' => ['integer', 'min:1'], 'limit' => ['integer', 'between:1,100']]);
        $page = $this->feed->page($user, $request->has('before') ? $request->integer('before') : null, $request->integer('limit', 20));
        // The page is right without this. It makes the next ones cheaper.
        if ($page->wake) {
            $this->stored->wake($user);
        }

        return new JsonResponse(['items' => $page->items, 'next' => $page->next]);
    }
}
