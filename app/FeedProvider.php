<?php

declare(strict_types=1);

namespace App;

use App\Feed\Settings;
use Illuminate\Support\ServiceProvider;

final class FeedProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Settings::class, fn (): Settings => new Settings(
            config()->integer('feed.celebrity_followers'),
            config()->integer('feed.batch'),
            config()->integer('feed.stored'),
            config()->integer('feed.trim_every'),
        ));
    }
}
