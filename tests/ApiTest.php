<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

final class ApiTest extends TestCase
{
    public function test_follow_post_read_and_delete(): void
    {
        $reader = $this->postJson('/api/users', ['name' => 'Mia'])->assertCreated()->json('id');
        $author = $this->postJson('/api/users', ['name' => 'Ines'])->assertCreated()->json('id');
        $this->putJson("/api/users/{$reader}/following/{$author}")->assertNoContent();
        $this->getJson("/api/users/{$author}")->assertOk()->assertExactJson(['id' => $author, 'name' => 'Ines', 'followers' => 1]);

        $posts = array_map(fn (int $n): int => $this->postJson('/api/posts', ['author_id' => $author, 'body' => "post {$n}"])
            ->assertCreated()->assertJson(['delivery' => 'pushing'])->json('id'), range(1, 3));
        $first = $this->getJson("/api/users/{$reader}/feed?limit=2")->assertOk()
            ->assertJsonPath('items.0.body', 'post 3')->assertJsonPath('items.0.source', 'merged')->json();
        $this->assertSame([$posts[2], $posts[1]], array_column($first['items'], 'id'));
        $this->getJson("/api/users/{$reader}/feed?limit=2&before={$first['next']}")->assertOk()
            ->assertJsonPath('items.0.id', $posts[0])->assertJsonPath('next', null)->assertJsonCount(1, 'items');

        Artisan::call('feed:work', ['--stop-when-empty' => true]);
        $this->getJson("/api/posts/{$posts[2]}")->assertOk()->assertJson(['delivery' => 'pushed']);
        $this->deleteJson("/api/posts/{$posts[2]}")->assertNoContent();
        $this->getJson("/api/posts/{$posts[2]}")->assertNotFound();
        $this->getJson("/api/users/{$reader}/feed")->assertJsonCount(2, 'items')->assertJsonPath('items.0.source', 'stored');

        $this->deleteJson("/api/users/{$reader}/following/{$author}")->assertNoContent();
        $this->getJson("/api/users/{$reader}/feed")->assertExactJson(['items' => [], 'next' => null]);
    }

    public function test_a_celebrity_post_is_merged(): void
    {
        config(['feed.celebrity_followers' => 1]);
        [$reader, $author] = $this->addUsers(2);
        $this->following->follow($reader, $author);

        $this->postJson('/api/posts', ['author_id' => $author, 'body' => 'hi'])->assertCreated()->assertJson(['delivery' => 'merged at read']);
        $this->getJson("/api/users/{$reader}/feed")->assertJsonPath('items.0.source', 'merged');
    }

    public function test_reading_wakes_a_sleeping_feed(): void
    {
        [$reader, $author] = $this->addUsers(2);
        $this->following->follow($reader, $author);
        $this->publisher->publish($author, 'hi');
        DB::update("UPDATE feeds SET last_read_at = now() - interval '40 days'");
        $this->assertSame(0, Artisan::call('feed:sleep'));
        $this->drain();

        $this->getJson("/api/users/{$reader}/feed")->assertJsonPath('items.0.source', 'older');
        $this->getJson("/api/users/{$reader}/feed")->assertJsonPath('items.0.source', 'stored');
    }

    public function test_errors_are_problem_documents(): void
    {
        [$user] = $this->addUsers(1);
        $this->assertProblem(404, 'urn:feedline:unknown-user', $this->getJson('/api/users/999/feed'));
        $this->assertProblem(404, 'urn:feedline:unknown-user', $this->postJson('/api/posts', ['author_id' => 999, 'body' => 'x']));
        $this->assertProblem(404, 'urn:feedline:unknown-post', $this->deleteJson('/api/posts/999'));
        $this->assertProblem(422, 'urn:feedline:self-follow', $this->putJson("/api/users/{$user}/following/{$user}"));
        $this->assertProblem(422, 'urn:feedline:invalid-request', $this->postJson('/api/posts', ['author_id' => $user, 'body' => '']));
        $this->assertProblem(422, 'urn:feedline:invalid-request', $this->getJson("/api/users/{$user}/feed?limit=101"));
        $this->assertProblem(422, 'urn:feedline:invalid-request', $this->getJson("/api/users/{$user}/feed?before=abc"));
        $this->assertProblem(404, 'about:blank', $this->getJson('/api/nothing'));
    }

    public function test_a_request_that_waits_too_long_can_be_sent_again(): void
    {
        [$reader, $author] = $this->addUsers(2);
        DB::connection('other')->beginTransaction();
        DB::connection('other')->select('SELECT 1 FROM users WHERE id = ? FOR UPDATE', [$author]);
        DB::statement("SET lock_timeout = '50ms'");

        $this->assertProblem(503, 'urn:feedline:database-busy', $this->putJson("/api/users/{$reader}/following/{$author}"));
        DB::connection('other')->rollBack();
        $this->putJson("/api/users/{$reader}/following/{$author}")->assertNoContent();
    }

    public function test_health_and_documentation(): void
    {
        $this->getJson('/health')->assertOk()->assertJson(['status' => 'ok']);
        $this->get('/docs/api')->assertOk();
        $this->assertCount(6, $this->getJson('/docs/api.json')->assertOk()->json('paths'));
    }

    /** @param  TestResponse<Response>  $response */
    private function assertProblem(int $status, string $type, TestResponse $response): void
    {
        $response->assertStatus($status)->assertHeader('Content-Type', 'application/problem+json')->assertJson(['type' => $type, 'status' => $status]);
    }
}
