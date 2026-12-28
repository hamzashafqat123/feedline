<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Feed\Following;
use App\Feed\Refusal;
use App\Feed\Users;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final readonly class UserController
{
    public function __construct(private Users $users, private Following $following) {}

    /** Add a user */
    public function store(Request $request): JsonResponse
    {
        $request->validate(['name' => ['required', 'string', 'max:60']]);

        return new JsonResponse($this->describe($this->users->add($request->string('name')->toString())), 201);
    }

    /** A user and the number of followers */
    public function show(int $user): JsonResponse
    {
        return new JsonResponse($this->describe($user));
    }

    /** Follow an author. The author's older posts are in the feed at once */
    public function follow(int $user, int $author): Response
    {
        $this->following->follow($user, $author);

        return new Response(status: 204);
    }

    /** Unfollow an author. The author's posts are out of the feed at once */
    public function unfollow(int $user, int $author): Response
    {
        $this->following->unfollow($user, $author);

        return new Response(status: 204);
    }

    /** @return array{id: int, name: string, followers: int} */
    private function describe(int $id): array
    {
        $user = DB::selectOne('SELECT id, name, followers FROM users WHERE id = ?', [$id]) ?? throw Refusal::unknownUser($id);

        return ['id' => $user->id, 'name' => $user->name, 'followers' => $user->followers];
    }
}
