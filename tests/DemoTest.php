<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;

final class DemoTest extends TestCase
{
    public function test_a_worker_dies_on_request_and_the_next_one_finishes_its_job(): void
    {
        config(['feed.celebrity_followers' => 3000, 'feed.batch' => 500]);
        Artisan::call('demo:seed');
        $this->assertStringContainsString('already', Artisan::output().(Artisan::call('demo:seed') === 0 ? Artisan::output() : ''));
        $this->get('/')->assertOk()->assertSee('Feedline');

        $state = $this->getJson('/demo/state')->assertOk()->json();
        $reader = $state['readers'][0]['id'];
        $this->assertSame([[2002, false], [5002, true]], array_map(fn (array $author): array => [$author['followers'], $author['celebrity']], $state['authors']));
        $this->getJson("/demo/compare/{$reader}")->assertOk()->assertJson(['same' => true, 'authors' => 402]);

        $post = $this->postJson('/api/posts', ['author_id' => $state['authors'][0]['id'], 'body' => 'hello'])->assertCreated()->json('id');
        $this->postJson('/demo/kill')->assertNoContent();
        $first = $this->demoWorker();
        $this->waitFor(fn (): bool => ! $first->isRunning(), 'the worker to die');
        $this->assertNotSame(0, $first->getExitCode());
        $this->getJson("/demo/state/{$reader}")->assertJson(['killing' => false, 'post' => ['id' => $post, 'delivery' => 'pushing', 'reached' => 0, 'killed_batch' => 0]]);

        $second = $this->demoWorker();
        $this->waitFor(fn (): bool => $this->getJson("/demo/state/{$reader}")->json('post.delivery') === 'pushed', 'the second worker');
        $second->signal(9);
        $second->wait();
        $this->assertCount(2002, $this->storedFor($post));
        $this->assertStoredFeedsAreComplete();
    }

    private function demoWorker(): Process
    {
        $worker = new Process(
            [PHP_BINARY, 'artisan', 'demo:work'], base_path(),
            ['DB_SCHEMA' => $this->schema, 'FEED_BATCH' => '500', 'FEED_CELEBRITY_FOLLOWERS' => '3000'], timeout: 200,
        );
        $worker->start();

        return $worker;
    }
}
