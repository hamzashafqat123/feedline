<?php

declare(strict_types=1);

namespace Tests;

use App\Feed\Settings;
use Illuminate\Support\Facades\DB;
use Tests\Support\Worker;

/** Everything at once: random users in four processes, and two workers, one of which is killed again and again. */
final class ConcurrentHistoryTest extends TestCase
{
    public function test_feeds_are_right_at_every_moment_and_at_the_end(): void
    {
        $this->useSettings(new Settings(celebrityFollowers: 6, batch: 2, stored: 6, trimEvery: 2));
        $users = $this->addUsers(10);
        $seed = random_int(1, 1_000_000);
        $this->closeGate();
        $people = array_map(
            fn (int $n): Worker => $this->worker([['gate', []], ['random', [$seed + $n, 200, $users]]]),
            range(0, 3),
        );
        $steady = $this->worker([['gate', []], ['workForever', []]]);
        $victim = $this->victim();
        $this->waitUntilAtGate($steady, $victim, ...$people);
        $this->openGate();

        $kills = 0;
        while ($this->areBusy($people)) {
            $this->waitFor(fn (): bool => $victim->hasPaused() || ! $this->areBusy($people), 'a worker to be killed');
            $kills += $victim->hasPaused() ? 1 : 0;
            $victim->kill();
            $victim = $this->victim();
        }
        // Each process has compared feeds with a plain query many times. A difference would be an error here.
        foreach ($people as $worker) {
            $this->assertGreaterThan(0, $worker->results()[1]['read'], "Seed {$seed}");
        }
        $victim->kill();
        $steady->kill();
        $this->worker([['workUntilEmpty', []]])->results();

        $this->assertGreaterThan(0, $kills);
        $this->assertFeedsAreRight(5);
        $this->assertSame([], DB::select('SELECT u.id FROM users u WHERE u.followers <> (SELECT count(*) FROM follows f WHERE f.author_id = u.id)'));
    }

    /**
     * @param  list<Worker>  $workers
     *
     * @phpstan-impure
     */
    private function areBusy(array $workers): bool
    {
        return array_filter($workers, fn (Worker $worker): bool => ! $worker->hasFinished()) !== [];
    }

    private function victim(): Worker
    {
        return $this->worker([['gate', []], ['workForever', []]], ['stopAfterWrite' => random_int(1, 8)]);
    }
}
