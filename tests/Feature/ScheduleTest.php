<?php

use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/** The scheduled task that runs this artisan command. */
function scheduledTask(string $command): Event
{
    return collect(app(Schedule::class)->events())->sole(fn (Event $event) => str_ends_with((string) $event->command, $command));
}

/** What `schedule:run` decides when the cron calls it at this time: true = the task starts. */
function startsAt(string $command, string $time): bool
{
    test()->travelTo(Carbon::parse($time, 'Europe/Paris'));
    $task = scheduledTask($command);

    return $task->isDue(app()) && $task->filtersPass(app());
}

/** The task ended well (exit code 0): what `schedule:run` does after it. */
function finishes(string $command): void
{
    $task = scheduledTask($command);
    $task->exitCode = 0;
    $task->callAfterCallbacks(app());
}

it('starts the morning routine at 09:00 and only once a day', function () {
    expect(startsAt('stagepilot:morning', '2026-10-13 08:50'))->toBeFalse()
        ->and(startsAt('stagepilot:morning', '2026-10-13 09:00'))->toBeTrue();

    finishes('stagepilot:morning');

    expect(startsAt('stagepilot:morning', '2026-10-13 09:10'))->toBeFalse()
        ->and(startsAt('stagepilot:morning', '2026-10-13 10:00'))->toBeFalse()
        // the next day, 09:00 again
        ->and(startsAt('stagepilot:morning', '2026-10-14 09:00'))->toBeTrue();
});

it('still starts the morning routine when the 09:00 cron run was skipped by a long preparation', function () {
    // 08:40: the worker starts a 30-minute preparation, alwaysdata skips the runs of 08:50 and 09:00
    expect(startsAt('stagepilot:morning', '2026-10-13 09:10'))->toBeTrue();

    finishes('stagepilot:morning');

    expect(startsAt('stagepilot:morning', '2026-10-13 09:20'))->toBeFalse();
});

it('does not start the morning routine in the afternoon of a day it was missed', function () {
    expect(startsAt('stagepilot:morning', '2026-10-13 11:50'))->toBeTrue()
        ->and(startsAt('stagepilot:morning', '2026-10-13 12:00'))->toBeFalse();
});

it('does not mark the day as done when the routine failed', function () {
    expect(startsAt('stagepilot:morning', '2026-10-13 09:00'))->toBeTrue();
    $task = scheduledTask('stagepilot:morning');
    $task->exitCode = 1;
    $task->callAfterCallbacks(app());

    // the next cron run tries again
    expect(startsAt('stagepilot:morning', '2026-10-13 09:10'))->toBeTrue();
});

it('starts the preparation at 08:00, or at the first cron run after it, once a day', function () {
    expect(startsAt('stagepilot:prepare', '2026-10-13 07:50'))->toBeFalse()
        ->and(startsAt('stagepilot:prepare', '2026-10-13 08:20'))->toBeTrue();

    finishes('stagepilot:prepare');

    expect(startsAt('stagepilot:prepare', '2026-10-13 08:30'))->toBeFalse()
        ->and(startsAt('stagepilot:prepare', '2026-10-13 09:00'))->toBeFalse()
        ->and(startsAt('stagepilot:prepare', '2026-10-14 08:00'))->toBeTrue();
});

it('keeps the preparation and the morning routine apart', function () {
    expect(startsAt('stagepilot:prepare', '2026-10-13 09:00'))->toBeFalse()
        ->and(startsAt('stagepilot:morning', '2026-10-13 08:59'))->toBeFalse();
});

it('never blocks the next morning for 24 hours after a run killed halfway', function () {
    expect(scheduledTask('stagepilot:morning')->expiresAt)->toBeLessThanOrEqual(60)
        ->and(scheduledTask('stagepilot:prepare')->expiresAt)->toBeLessThanOrEqual(60);
});

it('backs up the database from 02:30, or at the first cron run after it, once a day', function () {
    expect(startsAt('stagepilot:backup', '2026-10-13 02:20'))->toBeFalse()
        // the cron did not run at 02:30 exactly (busy, or another minute): the backup still starts
        ->and(startsAt('stagepilot:backup', '2026-10-13 02:40'))->toBeTrue();

    finishes('stagepilot:backup');

    expect(startsAt('stagepilot:backup', '2026-10-13 02:50'))->toBeFalse()
        ->and(startsAt('stagepilot:backup', '2026-10-14 02:30'))->toBeTrue();
});

it('rebuilds the demo account from 03:00, or at the first cron run after it, once a day', function () {
    config(['stagepilot.demo_enabled' => true]);

    expect(startsAt('stagepilot:demo-reset', '2026-10-13 02:50'))->toBeFalse()
        ->and(startsAt('stagepilot:demo-reset', '2026-10-13 03:10'))->toBeTrue();

    finishes('stagepilot:demo-reset');

    expect(startsAt('stagepilot:demo-reset', '2026-10-13 03:20'))->toBeFalse()
        ->and(startsAt('stagepilot:demo-reset', '2026-10-14 03:00'))->toBeTrue();
});

it('never rebuilds the demo account when the demo is turned off', function () {
    config(['stagepilot.demo_enabled' => false]);

    expect(startsAt('stagepilot:demo-reset', '2026-10-13 03:00'))->toBeFalse();
});

it('deletes the expired API tokens from 04:00, or at the first cron run after it, once a day', function () {
    expect(startsAt('sanctum:prune-expired --hours=24', '2026-10-13 03:50'))->toBeFalse()
        ->and(startsAt('sanctum:prune-expired --hours=24', '2026-10-13 04:20'))->toBeTrue();

    finishes('sanctum:prune-expired --hours=24');

    expect(startsAt('sanctum:prune-expired --hours=24', '2026-10-13 04:30'))->toBeFalse()
        ->and(startsAt('sanctum:prune-expired --hours=24', '2026-10-14 04:00'))->toBeTrue();
});

it('really deletes a token expired for more than a day, and keeps the others', function () {
    $user = User::factory()->create();
    $expired = $user->createToken('ancien', ['read'], now()->subDays(2))->accessToken;
    $recent = $user->createToken('récent', ['read'], now()->subHours(2))->accessToken;
    $valid = $user->createToken('valide', ['read'], now()->addDays(30))->accessToken;

    $this->artisan('sanctum:prune-expired --hours=24')->assertSuccessful();

    expect(PersonalAccessToken::whereKey($expired->id)->exists())->toBeFalse()
        ->and(PersonalAccessToken::whereKey($recent->id)->exists())->toBeTrue()
        ->and(PersonalAccessToken::whereKey($valid->id)->exists())->toBeTrue();
});
