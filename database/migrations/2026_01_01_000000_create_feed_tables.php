<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Hand-written SQL, because the partial indexes and the locking rules depend on the details. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE users (
                id        bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                name      text   NOT NULL,
                followers bigint NOT NULL DEFAULT 0 CHECK (followers >= 0)
            );

            CREATE TABLE follows (
                follower_id bigint NOT NULL REFERENCES users,
                author_id   bigint NOT NULL REFERENCES users,
                PRIMARY KEY (follower_id, author_id),
                CHECK (follower_id <> author_id)
            );
            -- Fan-out walks the followers of one author in this order.
            CREATE UNIQUE INDEX follows_by_author ON follows (author_id, follower_id);

            -- The id is also the place of a post in every feed. Publisher hands ids out in commit order.
            CREATE TABLE posts (
                id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                author_id  bigint NOT NULL REFERENCES users,
                body       text   NOT NULL,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                deleted_at timestamptz,
                pushed     boolean NOT NULL DEFAULT false -- true once every follower has it stored
            );
            CREATE INDEX posts_live ON posts (author_id, id DESC) WHERE deleted_at IS NULL;
            -- What a reader has to merge in: posts of celebrities, and fan-outs that are not finished.
            CREATE INDEX posts_to_merge ON posts (author_id, id DESC) WHERE NOT pushed AND deleted_at IS NULL;

            -- The queue. A row is written together with its post, and says how far the fan-out has come.
            CREATE TABLE fanout_jobs (
                post_id       bigint PRIMARY KEY REFERENCES posts,
                last_follower bigint NOT NULL DEFAULT 0
            );

            -- One row per user. The stored part of a feed has every pushed post with an id above the floor.
            CREATE TABLE feeds (
                user_id      bigint  PRIMARY KEY REFERENCES users,
                floor        bigint  DEFAULT 0, -- NULL: nothing is stored, or it is not complete
                awake        boolean NOT NULL DEFAULT true, -- false: fan-out skips this user
                last_read_at timestamptz NOT NULL DEFAULT now(),
                CHECK (awake OR floor IS NULL)
            );
            CREATE INDEX feeds_last_read ON feeds (last_read_at) WHERE awake;

            -- A cache. Rows may be left over (the reader checks follows and posts), but none may be missing.
            -- No foreign keys: they would cost two extra lookups for each row of a fan-out.
            CREATE TABLE feed_entries (
                user_id   bigint NOT NULL,
                post_id   bigint NOT NULL,
                author_id bigint NOT NULL,
                PRIMARY KEY (user_id, post_id) INCLUDE (author_id)
            );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE feed_entries, feeds, fanout_jobs, posts, follows, users');
    }
};
