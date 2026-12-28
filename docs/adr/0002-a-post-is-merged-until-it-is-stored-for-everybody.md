# 2. A post is merged at read until it is stored for every follower

**Status:** accepted

## Context

Fan-out takes time, and it can crash, run twice or run late. If readers trust the stored feeds alone, each of these is visible: a post is missing, or it appears late in the middle of what somebody is scrolling through. An author who crosses the celebrity threshold in mid-flight makes it worse, because a flag on the author says nothing about which of their posts were pushed.

## Decision

Each post has one flag, `pushed`. A worker sets it in the same transaction as the last batch. Reading is then one rule:

> Show the stored entries, and merge in every post of a followed author that is not `pushed`.

A post in the middle of its fan-out, a post whose worker died, and a celebrity post are the same case for the reader. A post that is found both ways is shown once, because both ways give the same id.

The stored part has a lower end, the `floor`. Everything pushed above it is there. Below it, the reader uses a plain query over follows and posts, so a trimmed feed does not end early. A trim moves the floor up in the same statement that deletes the entries.

Entries are only candidates: the reader joins follows and posts, so an unfollow or a delete works with its own commit, whatever is still stored.

## Consequences

- The feed equals a plain query at every moment. Workers decide how fast a read is, never what it shows. The tests can therefore compare the two at any time, also while everything runs.
- Crossing the threshold needs no migration. A post keeps the way it was published, and a pending job of a new celebrity is simply dropped.
- Late jobs, repeated jobs and leftover entries are harmless. Only a missing entry would be an error, so [`StoredFeeds`](../../app/Feed/StoredFeeds.php) has a single rule to keep.
- When the workers are far behind, reads merge more and become slower. They stay right.
- Each read looks into a small partial index once per followed author, even if there is nothing to merge.

## Alternatives

- **Trust the stored feed for ordinary authors.** Simpler to read, but every delay or crash becomes visible, and a cursor can skip posts that arrive late.
- **A celebrity flag on the author only.** After a change, old posts are either in no feed or found twice, unless a second job repairs them.
