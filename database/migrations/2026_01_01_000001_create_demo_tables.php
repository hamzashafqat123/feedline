<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Only for the demo page. The feed itself does not use it. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE demo_worker (
                only_row     boolean PRIMARY KEY DEFAULT true CHECK (only_row),
                kill         boolean NOT NULL DEFAULT false, -- the page wants the worker to die in its next batch
                killed_post  bigint,
                killed_batch bigint
            );
            INSERT INTO demo_worker DEFAULT VALUES;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE demo_worker');
    }
};
