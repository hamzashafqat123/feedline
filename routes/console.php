<?php

use App\Demo\Stage;
use App\Feed\FanOut;
use App\Feed\StoredFeeds;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('feed:work {--stop-when-empty : Exit when no job is left, instead of waiting for more}', function (FanOut $fanOut): void {
    while (true) {
        try {
            $batch = $fanOut->work();
        } catch (PDOException $e) {
            // The database may be restarting. The batch was rolled back, so nothing is lost by trying again.
            $this->option('stop-when-empty') && throw $e;
            report($e);
            sleep(1);

            continue;
        }
        if ($batch === null) {
            if ($this->option('stop-when-empty')) {
                return;
            }
            usleep(200_000);
        }
    }
})->purpose('Push new posts to the feeds of the followers');

Artisan::command('feed:sleep {--days=30}', function (StoredFeeds $feeds): void {
    $this->info($feeds->sleepUnreadFor((int) $this->option('days')).' feeds put to sleep');
})->purpose('Stop storing the feeds of users who have not read them for a while');

Artisan::command('demo:seed', function (Stage $stage): void {
    $this->info($stage->seed() ? 'Demo data added' : 'There is data already');
})->purpose('Add the people of the demo page to an empty database');

Artisan::command('demo:work', function (Stage $stage): void {
    config(['database.connections.outside' => config('database.connections.pgsql')]);
    $stage->work(DB::connection('outside'));
})->purpose('The worker of the demo page: slow, and it dies when the page says so')->setHidden();
