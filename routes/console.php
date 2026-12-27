<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Laravel\Telescope\TelescopeServiceProvider;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('scientific-metrics:refresh')
    ->daily()
    ->withoutOverlapping();

Schedule::command('system-health:check --scheduled')->everyFiveMinutes();

if (app()->environment('local') && app()->providerIsLoaded(TelescopeServiceProvider::class) && config('telescope.enabled')) {
    Schedule::command('telescope:prune --hours=48')
        ->daily()
        ->withoutOverlapping();
}
