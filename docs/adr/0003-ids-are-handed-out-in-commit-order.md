# 3. Ids are handed out in commit order, and a feed is sorted by id

**Status:** accepted

## Context

A cursor says "everything below this place". That works only if nothing new can appear below a place that a reader has passed. Time stamps have ties and depend on clocks. Ordinary sequence numbers are unique, but a transaction can take number 9, commit after number 10, and appear below it. A reader who saw 10 and only asks for newer posts never sees 9.

## Decision

Publishing takes one advisory lock just before the `INSERT`, and PostgreSQL releases it after the commit. So the ids of posts become visible in ascending order. The id is the whole order: unique, so no tie-breaker is needed, and the same for pushed, merged and queried posts. `created_at` is only shown.

## Consequences

- A cursor is a post id. New posts are always above it, so pages do not shift.
- A client that only looks for news can stop at the newest id it knows, and has missed nothing.
- If the author's process dies while it holds the lock, PostgreSQL rolls back and releases it.
- **Posting is serial.** Only the insert and the commit are inside the lock, but that includes the wait for the disk:

| Processes that post | Ids in commit order | Posts per second |
|---|---|---|
| 1 | yes | 478 |
| 1 | no | 558 |
| 4 | yes | 706 |
| 4 | no | 1,625 |

`php bench/run.php`, median of 5 rounds, under the conditions in the [README](../../README.md#benchmark).

## Alternatives

- **Sort by time and id.** A total order, but late commits still appear in the middle.
- **Show only posts older than the oldest running transaction.** No lock, but then one slow transaction anywhere in the database, a fan-out batch for example, hides all new posts.
- **Number the posts afterwards, in one background process.** Commits can then be grouped, so it goes further. It adds a process that must run before any post is visible. This is the step I would take when the lock becomes the limit.
