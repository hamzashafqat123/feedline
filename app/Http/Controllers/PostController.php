<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Feed\Publisher;
use App\Feed\Refusal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final readonly class PostController
{
    public function __construct(private Publisher $publisher) {}

    /** Publish a post. Followers see it as soon as this returns */
    public function store(Request $request): JsonResponse
    {
        $request->validate(['author_id' => ['required', 'integer', 'min:1'], 'body' => ['required', 'string', 'max:500']]);
        $id = $this->publisher->publish($request->integer('author_id'), $request->string('body')->toString());

        return new JsonResponse($this->describe($id), 201);
    }

    /** A post, and how it reaches the feeds */
    public function show(int $post): JsonResponse
    {
        return new JsonResponse($this->describe($post));
    }

    /** Delete a post. It is out of all feeds at once */
    public function destroy(int $post): Response
    {
        $this->publisher->delete($post);

        return new Response(status: 204);
    }

    /** @return array{id: int, author_id: int, body: string, created_at: string, delivery: string} */
    private function describe(int $id): array
    {
        $post = DB::selectOne(<<<'SQL'
            SELECT p.*, j.post_id IS NOT NULL AS pending
            FROM posts p LEFT JOIN fanout_jobs j ON j.post_id = p.id
            WHERE p.id = ? AND p.deleted_at IS NULL
            SQL, [$id]) ?? throw Refusal::unknownPost($id);

        return [
            'id' => $post->id, 'author_id' => $post->author_id, 'body' => $post->body, 'created_at' => $post->created_at,
            'delivery' => $post->pushed ? 'pushed' : ($post->pending ? 'pushing' : 'merged at read'),
        ];
    }
}
