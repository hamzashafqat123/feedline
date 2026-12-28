# Design notes

## Problem

A home feed shows the posts of everybody a user follows, newest first. Collecting them for every read costs more the more authors somebody follows. Writing each post into the feed of every follower makes reads cheap, but one post by an author with a million followers becomes a million writes. Most systems do both, and then the two halves have to agree.

## Approach

**What a feed is.** The posts of the authors followed now, without deleted ones, sorted by id. This plain query is the definition. Everything else makes it cheaper and may never change it.

**Two parts and a rest.** `feed_entries` stores up to 400 posts per user, written by workers. Posts that are not stored for everybody are merged in when somebody reads. Below the floor of the stored part, the plain query takes over. See [ADR 2](adr/0002-a-post-is-merged-until-it-is-stored-for-everybody.md).

**One order.** Ids are handed out in commit order. See [ADR 3](adr/0003-ids-are-handed-out-in-commit-order.md).

**The rule that must hold.** If a user follows an author, and a post of that author is `pushed` and above the user's floor, then the user has an entry for it. Who could break it, and why they do not:

| Event | Why nothing is missing |
|---|---|
| Somebody follows while a post is published | Both lock the author's row. Either the follow sees the post and stores it, or it commits before the post exists and the worker finds the follower |
| Somebody follows while the fan-out runs | The follow stores pending posts too, so it does not matter whether the worker has passed that user |
| Somebody unfollows and follows again | The same. Entries that are still there are skipped |
| A trim runs next to a fan-out | It only raises the floor, which promises less |
| A sleeping user wakes up | First "awake" is committed, then the feed is filled. Posts committed before the filling are seen by it. The workers of later ones see that the user is awake |

## Data model

```mermaid
erDiagram
    users ||--o{ follows : "follower, author"
    users ||--o{ posts : writes
    users ||--|| feeds : has
    posts ||--o| fanout_jobs : "until pushed"
    feeds ||--o{ feed_entries : stores
    users {
        bigint id
        bigint followers "decides push or merge"
    }
    posts {
        bigint id "the order"
        bigint author_id
        boolean pushed "stored for every follower"
        timestamptz deleted_at
    }
    fanout_jobs {
        bigint post_id
        bigint last_follower "progress"
    }
    feeds {
        bigint floor "complete above this id"
        boolean awake
    }
    feed_entries {
        bigint user_id
        bigint post_id
        bigint author_id
    }
```

## A worker dies, and somebody reads

```mermaid
sequenceDiagram
    participant A as Author
    participant P as PostgreSQL
    participant W1 as Worker 1
    participant W2 as Worker 2
    participant R as Reader
    A->>P: post 81 and its job, one commit
    W1->>P: entries for followers 1 to 500, progress 500, commit
    W1->>P: entries for followers 501 to 1000
    Note over W1: killed
    P->>P: rolls the open batch back, frees the job
    R->>P: read
    P-->>R: post 81 is not pushed yet: merged in, once
    W2->>P: takes the job, goes on after follower 500
    W2->>P: last batch, "pushed", job deleted, commit
    R->>P: read again
    P-->>R: the same page, now from the stored feed
```

## When things go wrong

| Event | Result |
|---|---|
| A worker dies | At most one batch is rolled back. The next worker goes on after the last commit |
| All workers are down | Posting and reading go on. Reads merge every new post and get slower |
| The process dies while it saves a post | Both the post and its job are there, or neither |
| The connection breaks during the commit of a post | The client cannot know the outcome. If it sends the post again, there may be two posts |
| A batch runs twice | The second one finds the entries and writes nothing |
| A lock is not free within 5 s | `503` with `Retry-After` |
| A client goes silent while it holds the order lock | Nobody can post until PostgreSQL ends its session, after 10 s |

## Trade-offs

- **Reads do a little more work than a pure push feed.** They check follows and deletions for each entry, and look for posts to merge. In return, an unfollow or a delete never waits for a worker.
- **Trimming is a matter of chance.** After an insert, a feed is trimmed with a probability of 1 in 32, so it holds some more than 400 posts. Checking the length each time would cost more than the insert.
- **An unfollow shortens the stored part.** It is not filled up again. Reads reach the floor earlier.
- **Inactive users are skipped.** `feed:sleep` stops storing for users who have not read for 30 days. Their next read uses the plain query and fills the feed.

## Limits

They are listed in the [README](../README.md#limits).

## At 100 times the traffic

1. **The order lock** goes first. Let one process number the posts in groups, or keep one sequence per region and give up the single order.
2. **Reads** go to replicas. A replica shows an older state that is consistent in itself, but a reader who is sent to an older replica for the next page could miss something. The cursor needs a log position to wait for.
3. **Feed entries** are the largest table, and it can be rebuilt. Partition it by user, move it to its own servers, or to Redis or a wide-column store. `pushed` may then be set only after that store has confirmed.
4. **One very large fan-out** can be split into ranges of followers, one job each. The post is pushed when the last range is done.
5. **Somebody who follows thousands of celebrities** makes the merge expensive. Keep a short shared list of recent posts per celebrity in memory.
