<?php

declare(strict_types=1);

/*
 * Breaks one rule at a time and runs the tests, to show that they notice. Every file is put back afterwards.
 * If this script is killed, the next run puts the files back first.
 *
 *   php scripts/mutate.php          all of them, one to two hours
 *   php scripts/mutate.php 4 7      only numbers 4 and 7
 */

use Symfony\Component\Process\Process;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';

const HOME = 'app/Feed/HomeFeed.php';
const FAN_OUT = 'app/Feed/FanOut.php';
const FEEDS = 'app/Feed/StoredFeeds.php';
const PUBLISHER = 'app/Feed/Publisher.php';
const FOLLOWING = 'app/Feed/Following.php';

/** @var list<array{string, list<array{string, string, string}>}> $mutations  what breaks, and [file, search, replace] */
$mutations = [
    ['Read: show a post twice if it is both stored and merged', [
        [HOME, 'SELECT id, max(source) AS source FROM (SELECT * FROM stored UNION ALL SELECT * FROM merged) both_parts
            GROUP BY id ORDER BY', 'SELECT id, source FROM (SELECT * FROM stored UNION ALL SELECT * FROM merged) both_parts
            ORDER BY'],
    ]],
    ['Read: merge only celebrities, and trust the workers for the rest', [
        [HOME, 'AND NOT pushed AND deleted_at IS NULL', 'AND NOT pushed AND deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM fanout_jobs j WHERE j.post_id = posts.id)'],
    ]],
    ['Read: do not check that the author is still followed', [
        [HOME, 'JOIN follows f ON f.follower_id = e.user_id AND f.author_id = e.author_id', ''],
    ]],
    ['Read: do not check that a stored post was deleted', [
        [HOME, 'JOIN posts p ON p.id = e.post_id AND p.deleted_at IS NULL', 'JOIN posts p ON p.id = e.post_id'],
    ]],
    ['Read: stop at the end of the stored part', [
        [HOME, 'AND (SELECT count(*) FROM recent) < :limit', 'AND (SELECT count(*) FROM recent) < 0 * :limit'],
    ]],
    ['Read: forget the post exactly at the floor', [
        [HOME, 'AND id <= (SELECT coalesce(floor', 'AND id < (SELECT coalesce(floor'],
    ]],
    ['Read: include the post at the cursor again', [
        [HOME, 'AND e.post_id < :before', 'AND e.post_id <= :before'],
    ]],
    ['Post: hand out ids without waiting for earlier commits', [
        [PUBLISHER, 'SELECT pg_advisory_xact_lock(?)', 'SELECT ?::bigint'],
    ]],
    ['Post: queue the job after the commit', [
        [PUBLISHER, 'return $this->db->transaction(function () use ($author, $body): int {', '$id = $this->db->transaction(function () use ($author, $body): int {'],
        [PUBLISHER, 'SELECT id FROM post WHERE :followers::bigint < :celebrity::bigint', 'SELECT id FROM post WHERE :followers::bigint < :celebrity::bigint AND false'],
        [PUBLISHER, "        });\n    }", "        });\n        \$this->db->insert('INSERT INTO fanout_jobs SELECT ?::bigint FROM users WHERE id = ? AND followers < ?', [\$id, \$author, \$this->settings->celebrityFollowers]);\n\n        return \$id;\n    }"],
    ]],
    ['Post: do not lock the author against a follow at the same time', [
        [PUBLISHER, 'WHERE id = ? FOR SHARE', 'WHERE id = ?'],
    ]],
    ['Follow: do not store the older posts', [
        [FOLLOWING, '            $this->feeds->backfill($follower, $author);', ''],
    ]],
    ['Follow: leave posts to a fan-out that has passed this user already', [
        [FEEDS, 'deleted_at IS NULL AND (pushed OR EXISTS (SELECT 1 FROM fanout_jobs j WHERE j.post_id = posts.id))', 'deleted_at IS NULL AND pushed'],
    ]],
    ['Fan-out: fail if an entry exists already', [
        [FAN_OUT, "                ON CONFLICT DO NOTHING\n", ''],
    ]],
    ['Fan-out: call a post pushed after its first batch', [
        [FAN_OUT, '$done = $served < $this->settings->batch;', '$done = true;'],
    ]],
    ['Fan-out: skip a follower between two batches', [
        [FAN_OUT, "last_follower = ? WHERE post_id = ?', [\$last,", "last_follower = ? WHERE post_id = ?', [\$last + 1,"],
    ]],
    ['Fan-out: save entries and progress in separate transactions', [
        [FAN_OUT, 'return $this->db->transaction(function (): ?Batch {', 'return (fn (\Closure $work): ?Batch => $work())(function (): ?Batch {'],
    ]],
    ['Fan-out: go on pushing after the author became a celebrity', [
        [FAN_OUT, '$job->deleted || $job->followers >= $this->settings->celebrityFollowers', '$job->deleted'],
    ]],
    ['Fan-out: call a post pushed when its job was dropped', [
        [FAN_OUT, "                \$this->db->delete('DELETE FROM fanout_jobs WHERE post_id = ?', [\$job->post_id]);\n\n                return", "                \$this->db->delete('DELETE FROM fanout_jobs WHERE post_id = ?', [\$job->post_id]);\n                \$this->db->update('UPDATE posts SET pushed = true WHERE id = ?', [\$job->post_id]);\n\n                return"],
    ]],
    ['Fan-out: write entries below the floor', [
        [FAN_OUT, 'AND (f.floor IS NULL OR f.floor < :post::bigint)', ''],
    ]],
    ['Trim: drop entries without raising the floor', [
        [FEEDS, 'UPDATE feeds SET floor = greatest(feeds.floor, cut.post_id)', 'UPDATE feeds SET floor = feeds.floor'],
        [FEEDS, 'RETURNING feeds.user_id, feeds.floor', 'RETURNING feeds.user_id, cut.post_id AS floor'],
    ]],
    ['Trim: never', [
        [FEEDS, 'if ($users === []) {', 'if (true) {'],
    ]],
    ['Trim: give a floor to a feed that is not stored', [
        [FEEDS, "AND floor IS NOT NULL\n", "\n"],
    ]],
    ['Wake up in one transaction', [
        [FEEDS, "'UPDATE feeds SET awake = true, last_read_at = now()", "'UPDATE feeds SET last_read_at = now()"],
        [FEEDS, 'WHERE user_id = ? AND awake AND floor IS NULL', 'WHERE user_id = ? AND floor IS NULL'],
        [FEEDS, "'UPDATE feeds SET floor = 0", "'UPDATE feeds SET awake = true, floor = 0"],
    ]],
];

$restore = function (): void {
    foreach (glob('app/Feed/*.mutation-backup') ?: [] as $backup) {
        rename($backup, substr($backup, 0, -strlen('.mutation-backup')));
    }
};
$restore();
register_shutdown_function($restore);
if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler(fn () => exit(1));
}

/** @return array{failed: int, names: list<string>, output: string} */
$test = function (string $filter): array {
    $process = new Process(
        [PHP_BINARY, 'vendor/bin/phpunit', '--colors=never', '--filter', $filter],
        env: ['TEST_PATIENCE' => '30', 'TEST_HISTORIES' => '20'], timeout: 1800,
    );
    $process->run();
    $output = $process->getOutput();
    if (! preg_match('/^(OK|Tests:) /m', $output)) {
        throw new RuntimeException("The tests did not run:\n".$output.$process->getErrorOutput());
    }
    preg_match_all('/(?:Errors|Failures): (\d+)/', $output, $counts);
    preg_match_all('/^\d+\) Tests\\\\(.+?)\s*$/m', $output, $names);

    return ['failed' => (int) array_sum(array_map(intval(...), $counts[1])), 'names' => $names[1], 'output' => $output];
};
$chosen = 'FanOutTest|StoredFeedsTest|RaceTest|CrashTest|PagingTest';
$random = 'RandomHistoryTest';

$wanted = array_map(intval(...), array_slice($argv, 1));
$baseline = $test("{$chosen}|{$random}");
if ($baseline['failed'] > 0) {
    fwrite(STDERR, "The tests must pass before anything is broken on purpose.\n".$baseline['output']);
    exit(1);
}
echo "Unchanged code: all tests pass\n";

$survivors = 0;
foreach ($mutations as $i => [$name, $edits]) {
    if ($wanted !== [] && ! in_array($i + 1, $wanted, true)) {
        continue;
    }
    foreach ($edits as [$file, $search, $replace]) {
        $code = (string) file_get_contents($file);
        substr_count($code, $search) === 1 || throw new RuntimeException("'{$name}' no longer matches {$file}: {$search}");
        is_file("{$file}.mutation-backup") || copy($file, "{$file}.mutation-backup");
        file_put_contents($file, str_replace($search, $replace, $code));
    }
    $result = $test($chosen);
    $history = $test($random);
    $restore();

    $caught = $result['failed'] + $history['failed'] > 0;
    printf("%2d. %s: %s. Chosen cases: %d failed. Random histories: %s\n", $i + 1, $name, $caught ? 'caught' : 'NOT NOTICED', $result['failed'], $history['failed'] > 0 ? 'failed' : 'passed');
    foreach (array_slice(array_unique($result['names']), 0, 4) as $testName) {
        echo "      {$testName}\n";
    }
    $survivors += $caught ? 0 : 1;
}
exit($survivors > 0 ? 1 : 0);
