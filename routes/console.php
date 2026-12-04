<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
 * StagePilot's daily rhythm (needs `php artisan schedule:work` + `php artisan queue:work`, or a cron in production):
 *  - 08:00 prepare the next applications (websites, emails, verified hooks), never sends anything
 *  - 09:00 read replies, queue today's emails (spaced 1 to 3 min apart), email the summary
 *
 * In production the cron runs every 10 minutes and alwaysdata skips a run while the previous one is still busy:
 * a preparation job can last up to 30 minutes, so the run of 08:00 or 09:00 can be skipped. A task tied to one
 * exact minute would then be lost for the day. So each of them is due from its time to the end of its window,
 * once a day: it starts at 08:00 / 09:00, or at the first run after if the cron was busy.
 */
$oncePerDay = function (string $command, string $window): Event {
    $key = "schedule:{$command}:last-day";

    return Schedule::command($command)
        ->cron($window)
        ->skip(fn () => Cache::get($key) === today()->toDateString())
        ->onSuccess(fn () => Cache::put($key, today()->toDateString(), now()->addDays(2)))
        // a run killed halfway (deployment, server restart) frees the lock after 1 hour, not 24
        ->withoutOverlapping(60);
};
$oncePerDay('stagepilot:prepare', '* 8 * * *');     // any minute from 08:00 to 08:59
$oncePerDay('stagepilot:morning', '* 9-11 * * *');  // any minute from 09:00 to 11:59
// 02:30 database backup, the last 14 days are kept (same rule: tied to 02:30 only, a busy cron lost it for the day)
$oncePerDay('stagepilot:backup', '30-59 2 * * *');  // any minute from 02:30 to 02:59
// 03:00 the public demo account is rebuilt, whatever visitors did with it
$oncePerDay('stagepilot:demo-reset', '* 3 * * *')    // any minute from 03:00 to 03:59
    ->when(fn () => config('stagepilot.demo_enabled'));
// 04:00 API tokens expired for more than 24 hours are deleted (they are refused anyway: this only keeps the
// personal_access_tokens table from growing without end); same rule of the first free cron run
$oncePerDay('sanctum:prune-expired --hours=24', '* 4 * * *');  // any minute from 04:00 to 04:59
