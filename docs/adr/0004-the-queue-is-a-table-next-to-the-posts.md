# 4. The queue is a table next to the posts, and the job is its own progress

**Status:** accepted

## Context

A job must not be lost between saving the post and queueing. A worker must be able to stop anywhere. With a separate broker, the post and the message are two writes, and a crash in between loses one of them. An outbox solves that, but it needs a second process, and the message can still arrive twice.

## Decision

`fanout_jobs` has one row for each unfinished post: the post and the last follower served. The statement that inserts the post inserts the job.

A worker does one batch per transaction:

1. It takes the oldest free job with `FOR UPDATE SKIP LOCKED`, and so keeps other workers away until the commit.
2. It stores the post for the next 500 followers, in the order of their ids. Entries that exist already are skipped.
3. It saves the last follower, or, after the last batch, marks the post as pushed and deletes the job.

## Consequences

- Entries and progress commit together. A killed worker loses at most one open batch, and the next one goes on exactly there.
- There is no timeout to choose. PostgreSQL frees the job when the connection of a dead worker closes. If a whole machine disappears, that takes until `idle_in_transaction_session_timeout`, 10 seconds here.
- If a batch does run twice, for example after a restored backup or by hand, the primary key makes it harmless.
- One post is pushed by one worker at a time. More workers help with many posts, not with one.
- Idle workers ask five times a second. `LISTEN` and `NOTIFY` would avoid that.

## Alternatives

- **Laravel's database queue.** It can be in the same transaction too. But a job there is reserved until a timeout, which must be longer than the longest fan-out, and the progress would need a table of its own anyway.
- **Redis with Horizon.** Faster, and the usual choice at a larger scale. It needs an outbox to be as safe as this.
