# Feedline

A news feed service in Laravel and PostgreSQL. It pushes ordinary posts to every follower and merges celebrity posts in at read time, and nobody can tell the difference.

[![CI](https://github.com/hamzashafqat123/feedline/actions/workflows/ci.yml/badge.svg)](https://github.com/hamzashafqat123/feedline/actions/workflows/ci.yml) [![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

![Demo page: a worker was killed in batch 11 of 21, and the reader still sees the post once](docs/screenshot.jpg)

*A worker was just killed in the middle of a fan-out. Its open batch is gone, and the post is in the reader's feed anyway, once.*

This is a reference implementation of one problem. It has never run a real social network.

## What it does

- Follow, unfollow, post, delete, and read a home feed with a cursor.
- Pushes a post into the stored feeds of all followers, in batches, by queue workers.
- Does not push posts of authors with many followers. One such post is one row, not a write storm.
- Keeps 400 posts per user. Older ones come from a query, in the same order and without a gap.
- Stops storing feeds that nobody reads, and fills them again when the user comes back.

**The guarantee:** every follower sees each post exactly once and in one fixed order, whether it was pushed or merged. This holds while workers crash, run twice or run late, and while an author crosses the celebrity threshold.

## Why it's interesting

- **Correctness does not depend on the workers.** Readers merge in every post that is not yet stored for all followers. A slow fan-out, a dead worker and a celebrity are the same case, handled by one flag per post. The core is [`HomeFeed.php`](app/Feed/HomeFeed.php) and [`FanOut.php`](app/Feed/FanOut.php).
- **The definition is testable.** A feed must equal a plain query over follows and posts, at every moment. The tests compare the two while everything else is running.
- **Late commits cannot slip in below a cursor.** Post ids are handed out in commit order, so new posts are always on top.
- **A job is its own progress.** Entries and progress commit together. The next worker goes on exactly where the last commit was, and no timeout is involved.
- **The numbers include the ones that speak against it.** With few follows, a plain query is faster than this whole design. See the [benchmark](#benchmark).

## Architecture

```mermaid
flowchart LR
    C[Client] --> API[Laravel API]
    API -- "post and job, one commit" --> P[(posts)]
    API -- "post and job, one commit" --> J[(fanout_jobs)]
    J --> W[Workers]
    W -- "500 followers per transaction" --> E[(feed_entries)]
    subgraph H[HomeFeed, one SQL statement]
        direction TB
        S[stored entries]
        M[posts not pushed yet,<br/>or never]
        O[below the floor:<br/>plain query]
    end
    E --> S
    P --> M
    P --> O
    H --> API
```

| Part | Role |
|---|---|
| [`app/Feed`](app/Feed) | The core, about 440 lines. `Publisher` and `Following` write, `FanOut` is the worker, `StoredFeeds` fills and trims, `HomeFeed` reads. |
| [`database/migrations`](database/migrations) | The tables, in SQL. |
| [`app/Http`](app/Http) | Validation, status codes and problem+json errors. |
| [`app/Demo`](app/Demo) | The demo page, its slow worker, and the plain query for comparison. |
| [`scripts/LocalPostgres.php`](scripts/LocalPostgres.php) | Runs a real PostgreSQL 16 as a child process on Windows. |

More detail: [design notes](docs/DESIGN.md) and the decision records on [when to push](docs/adr/0001-push-below-ten-thousand-followers.md), [merging until stored](docs/adr/0002-a-post-is-merged-until-it-is-stored-for-everybody.md), [the order](docs/adr/0003-ids-are-handed-out-in-commit-order.md) and [the queue](docs/adr/0004-the-queue-is-a-table-next-to-the-posts.md).

## How I know it works

60 tests run against a real PostgreSQL 16, not a mock. Workers in the race and crash tests are separate operating system processes.

| Test | What it shows |
|---|---|
| [`RandomHistoryTest`](tests/RandomHistoryTest.php) | 60 random histories of 90 steps: follow, unfollow, post, delete, a threshold that moves, killed workers, repeated jobs, stale batches, sleeping users. After each step, two feeds are read page by page and compared with a model made of two PHP arrays |
| [`ConcurrentHistoryTest`](tests/ConcurrentHistoryTest.php) | 4 processes do 800 random things while one worker runs and another is killed again and again. Feeds are compared with a plain query in the same snapshot all the time |
| [`CrashTest`](tests/CrashTest.php) | A worker is killed after each of the 13 writes of a fan-out. The next one writes exactly the missing entries. An author's process is killed just before and just after its commit |
| [`RaceTest`](tests/RaceTest.php) | Two workers inside the same batch, a post against a follow in both orders, a late commit, an unfollow during an open batch, a post while a feed is being filled. Locks hold each process at its place |
| [`PagingTest`](tests/PagingTest.php) | A reader scrolls while 3 processes post and 2 push. No page repeats or skips a post, and a client that only asks for news gets all 120 once |
| [`FanOutTest`](tests/FanOutTest.php), [`StoredFeedsTest`](tests/StoredFeedsTest.php) | An author crosses the threshold in the middle and back again. Late jobs, trimming, and reading past the stored part |

No test depends on speed. The race, crash, paging and concurrency tests passed ten times in a row while other programs kept the laptop busy, and once more with random pauses of up to 0.2 seconds after statements (`TEST_PAUSES=1`).

I also broke the code on purpose, one rule at a time, with [`scripts/mutate.php`](scripts/mutate.php). It runs all of these except `ConcurrentHistoryTest`, with 20 random histories, each time, and puts the code back:

| Change | Chosen cases that failed | Random histories |
|---|---|---|
| Read: show a post twice if it is both stored and merged | 17 | failed |
| Read: merge only celebrities, and trust the workers for the rest | 23 | failed |
| Read: do not check that the author is still followed | 1 | passed |
| Read: do not check that a stored post was deleted | 3 | failed |
| Read: stop at the end of the stored part | 11 | failed |
| Read: forget the post exactly at the floor | 8 | failed |
| Read: include the post at the cursor again | 10 | failed |
| Post: hand out ids without waiting for earlier commits | 3 | passed |
| Post: queue the job after the commit | 1 | passed |
| Post: do not lock the author against a follow at the same time | 2 | passed |
| Follow: do not store the older posts | 6 | failed |
| Follow: leave posts to a fan-out that has passed this user already | 3 | failed |
| Fan-out: fail if an entry exists already | 3 | failed |
| Fan-out: call a post pushed after its first batch | 31 | failed |
| Fan-out: skip a follower between two batches | 30 | failed |
| Fan-out: save entries and progress in separate transactions | 15 | passed |
| Fan-out: go on pushing after the author became a celebrity | 1 | failed |
| Fan-out: call a post pushed when its job was dropped | 1 | failed |
| Fan-out: write entries below the floor | 1 | passed |
| Trim: drop entries without raising the floor | 9 | failed |
| Trim: never | 16 | failed |
| Trim: give a floor to a feed that is not stored | 1 | passed |
| Wake up in one transaction | 1 | passed |

Three gaps came to light on the way. Writing entries below the floor and giving a floor to a feed that was never filled were not noticed at first, so I made one test stricter and wrote another. And a cursor that does not move sent the tests into an endless loop, where they now fail.

## Benchmark

`php bench/run.php` on an Intel i5-8250U laptop (4 cores, 8 threads) with 8 GB RAM, Windows 11 and PHP 8.3. Other programs were busy at the same time, so treat this as a rough guide. PostgreSQL has 16 MB of shared buffers, all data fits in memory, and commits are synchronous. No HTTP is involved.

**First page of 20 posts.** 500 authors with 40 posts each, 10 of the reader's authors are celebrities. Median of 300 reads, and the 99th percentile:

| Authors followed | Everything pushed | Hybrid | Everything pulled | Hybrid, below the stored part |
|---|---|---|---|---|
| 50 | 3.1 / 5.9 ms | 2.7 / 5.0 ms | **1.2** / 2.3 ms | 2.8 / 5.6 ms |
| 200 | 2.6 / 4.2 ms | 2.8 / 5.5 ms | 2.4 / 4.6 ms | 4.6 / 9.0 ms |
| 500 | 2.9 / 5.3 ms | 3.3 / 7.6 ms | 4.6 / 11.2 ms | 8.0 / 19.7 ms |

- Merging 10 celebrities cannot be told apart from having their posts stored.
- **The pull query wins for people who follow few authors.** Its cost grows with the number of follows, and that of the hybrid hardly does. But the larger statement needs more planning: about 2.6 of 6.4 ms in a separate measurement on the demo data.
- So on one machine with everything in memory, pushing pays off only for people who follow several hundred authors, and even then it saves milliseconds.

**One post by an author with 20,000 followers.** Median of 5:

| Method | Feed rows written | Time until done | Write-ahead log |
|---|---|---|---|
| Pushed, 1 worker | 20,000 | 971 ms | 16,607 KB |
| Merged at read | 0 | 3.4 ms | 33 KB |

**Fan-out throughput.** 10 posts to 2,000 followers each, into full feeds that are trimmed too. Median of 5 rounds, with the slowest and fastest:

| Workers | Entries per second | Range |
|---|---|---|
| 1 | 13,893 | 11,224 to 16,362 |
| 2 | 21,266 | 14,995 to 28,177 |
| 4 | 26,820 | 17,672 to 32,044 |

An earlier run on a busier laptop gave 14,964, 13,290 and 17,627 entries per second. Its reads took about twice as long, with the same picture: the pull query won at 50 follows (2.3 against 5.4 ms) and lost at 500 (10.4 against 6.1 ms).

[ADR 1](docs/adr/0001-push-below-ten-thousand-followers.md) explains what these numbers mean for the threshold, and [ADR 3](docs/adr/0003-ids-are-handed-out-in-commit-order.md) what the strict order costs.

## Tech stack

PHP 8.3, Laravel 13, PostgreSQL 16, PHPUnit, PHPStan, Pint, Docker, GitHub Actions.

## API overview

| Method | Path | Purpose |
|---|---|---|
| POST | `/api/users` | Add a user |
| GET | `/api/users/{user}` | Name and number of followers |
| PUT, DELETE | `/api/users/{user}/following/{author}` | Follow or unfollow. Doing it twice is fine |
| GET | `/api/users/{user}/feed?limit=20&before=...` | A page of the feed. For the next one, send `next` as `before` |
| POST | `/api/posts` | Publish |
| GET, DELETE | `/api/posts/{post}` | A post and how it is delivered, or delete it |
| GET | `/health` | `503` if the database does not answer |
| GET, POST | `/demo/...` | For the demo page |

The API reference is at `/docs/api`. Each item in a feed says where it came from: `stored`, `merged` or `older`. That is for learning; a real API would leave it out.

## Run locally

Needs Windows, PHP 8.3 with `pdo_pgsql`, `curl`, `mbstring`, `openssl` and `zip`, and Composer. No Docker and no installed PostgreSQL.

```powershell
composer install
php scripts/demo.php
```

Open http://127.0.0.1:8304. The first run downloads PostgreSQL 16 (24 MB, about 100 MB unpacked) into `.postgres` in this folder and checks its checksum. Ctrl+C stops the web server, the worker and PostgreSQL. The data is kept for the next start; delete `.postgres/demo` to begin again.

To try the API, with the demo running:

```powershell
$api = "http://127.0.0.1:8304/api"
$ann = Invoke-RestMethod $api/users -Method Post -ContentType application/json -Body '{"name": "Ann"}'
$bob = Invoke-RestMethod $api/users -Method Post -ContentType application/json -Body '{"name": "Bob"}'
Invoke-RestMethod "$api/users/$($bob.id)/following/$($ann.id)" -Method Put
Invoke-RestMethod $api/posts -Method Post -ContentType application/json -Body "{`"author_id`": $($ann.id), `"body`": `"Hello`"}"
(Invoke-RestMethod "$api/users/$($bob.id)/feed").items
```

Run the last line again after a second: `source` changes from `merged` to `stored`, and nothing else does.

On Linux or macOS, set `DB_URL` to a PostgreSQL 16 server first, as in [`.env.example`](.env.example). The worker for real use is `php artisan feed:work`; start as many as you like. `php artisan feed:sleep` belongs in a daily schedule.

## Run tests

```powershell
composer test
composer lint
composer analyse
```

The tests take three to four minutes on the laptop above. They start the same local PostgreSQL and stop it at the end. To use another server, set `FEEDLINE_TEST_DB_URL` first. CI does that with a `postgres:16` container. Each test uses a schema of its own and drops it.

`composer mutate` breaks the code on purpose, as described above. It takes one to two hours.

## Run with Docker

```powershell
docker compose up --build
```

This starts PostgreSQL 16, the API and the demo worker at http://localhost:8304.

## Limits

- **No sign-in.** Anyone who can reach the API can post and read as anybody. It listens on 127.0.0.1 only.
- **Posting is serial.** Handing out ids in commit order allows one commit at a time, about 700 posts per second here with 4 processes, against 1,600 without the order.
- **A popular author is a queue too.** Each follow locks the author's row, so follows of one author, and that author's posts, commit one after another.
- **One post is pushed by one worker at a time.** More workers help with many posts, not with a large one.
- **A post that is sent twice is two posts.** There is no idempotency key for a client that lost the answer.
- **A page is right for the moment it is read.** An unfollow or a delete between two pages takes effect on the next page.
- **No ranking, reposts, private accounts or blocks.** The feed is in time order.
- **One PostgreSQL server.** Reading from replicas would need more, see the [design notes](docs/DESIGN.md#at-100-times-the-traffic).
- **The local demo serves one web request at a time**, because PHP's built-in server does.

## Prior art

- [Scalable-feed-system](https://github.com/Karthikrishna05/Scalable-feed-system) by Karthik K, in Django with Celery and Redis. I read its README, models, views, signal handler, fan-out task and `warm_redis` command. It pushes post ids into Redis lists, merges posts of authors marked as celebrities at read time, and compares push with pull in a load test. Its honest list of limits, such as the missing measurement of write costs, was a good checklist. What I did differently follows from questions it left open: a post is merged until its fan-out is finished, so it is visible at once; delivery is recorded per post, so an author can cross the threshold; the job is saved together with the post; the order has no ties; and a feed goes on after its trimmed end.
- PostgreSQL 16 documentation: [`SKIP LOCKED`](https://www.postgresql.org/docs/16/sql-select.html), [Read Committed](https://www.postgresql.org/docs/16/transaction-iso.html#XACT-READ-COMMITTED) and [explicit locking](https://www.postgresql.org/docs/16/explicit-locking.html), which the arguments in the design notes rest on.

No code was copied from any of these.

## Project structure

```
app/       Feed (the core), Http, Demo
database/  migrations
routes/    api, demo, and the worker commands
tests/     one file per promise, and Support for the processes
bench/     the benchmark
scripts/   demo, mutate, smoke test, local PostgreSQL
docs/      DESIGN.md, adr/
```

## What I'd add next

- An idempotency key for posting.
- Numbering posts in groups by one process, to lift the limit on posts per second.
- A cheaper statement for users who follow few authors, since the plain query wins there.

Hamza Shafqat · https://hamza-shafqat.pages.dev
