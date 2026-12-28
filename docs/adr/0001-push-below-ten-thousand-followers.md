# 1. Push posts of authors with fewer than 10,000 followers, and merge the others

**Status:** accepted

## Context

Pushing costs one write per follower and post. Merging costs one index lookup per followed author and read. The usual reason for doing both is that some authors have so many followers that one post becomes a write storm. The question is where to draw the line.

## Measurements

One post by an author with 20,000 followers, `php bench/run.php`, median of 5:

| Method | Feed rows written | Time until done | Write-ahead log |
|---|---|---|---|
| Pushed, 1 worker | 20,000 | 971 ms | 16,607 KB |
| Merged at read | 0 | 3.4 ms | 33 KB |

First page for a reader with 10 celebrities among the followed authors, median of 300 reads:

| Authors followed | Celebrity posts pushed | Celebrity posts merged |
|---|---|---|
| 50 | 3.1 ms | 2.7 ms |
| 200 | 2.6 ms | 2.8 ms |
| 500 | 2.9 ms | 3.3 ms |

So ten merged celebrities cost a reader nothing that this benchmark can see, and the storm is real.

## What the numbers say about the threshold

It is tempting to look for the number of followers at which both ways cost the same. There is none. For an author with F followers who posts P times a day, and whose followers read R times a day:

- pushing costs F × P writes
- merging costs F × R lookups

F is on both sides. The total depends on how often people post compared with how often they read, not on fame. What does grow with F is the size of one burst: how long one post keeps a worker busy, delays all posts behind it, and floods the log. The threshold is a limit for that burst.

## Decision

An author with 10,000 followers or more is a celebrity (`FEED_CELEBRITY_FOLLOWERS`). At the measured rate, the largest fan-out then takes a worker less than a second.

The choice is made once per post, when it is published. A worker checks again before each batch and drops the job if the author has become a celebrity meanwhile. The post then stays merged for ever.

There is no margin between becoming a celebrity and ceasing to be one. Crossing the line changes nothing for posts that exist, so crossing it often does no harm.

## Consequences

- The largest burst has a fixed size, whoever posts.
- A reader who follows thousands of celebrities pays for all of them at each read. Nothing here limits that.
- Old posts of a former celebrity stay merged. A few index entries is all they cost.

## Alternatives

- **Push everything.** The simplest read. One post by the largest author decides how late everybody else's posts are stored.
- **Merge everything.** In the [benchmark](../../README.md#benchmark) this was the fastest way for people who follow few authors, and it needs no workers at all. It is the right start for a small service. Its cost grows with each followed author, and the lookups become disk reads when the posts no longer fit in memory. I did not measure that second case.
- **Decide per follower and author**, by how often one reads and the other posts. This follows the cost formula best, but needs statistics for each pair and another rule for each follow.
