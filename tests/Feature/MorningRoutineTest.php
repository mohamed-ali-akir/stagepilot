<?php

use App\Models\User;
use App\Services\ApplicationSender;
use App\Services\EmailComposer;
use App\Services\Hooks\HookRules;
use App\Services\Mail\Mailbox;
use Illuminate\Support\Facades\Exceptions;

it('no longer emails a summary every morning once the internship is found', function () {
    onAWeekday();
    $mailbox = fakeMailbox();
    $done = student(['internship_found_at' => now()->subWeek(), 'paused' => true]);
    $searching = student();

    $this->artisan('stagepilot:morning')->assertSuccessful();

    expect(collect($mailbox->sent)->pluck('to'))->toContain($searching->email)->not->toContain($done->email);
});

it('keeps going with the next students when one of them breaks the routine', function () {
    onAWeekday();
    $mailbox = fakeMailbox();
    Exceptions::fake();
    $broken = student();
    $broken->update(['name' => 'Alice Cassée']);
    $next = student();
    $next->update(['name' => 'Bruno Suivant']);
    // the sender breaks for the first student only (corrupted data, database hiccup...)
    app()->instance(ApplicationSender::class, new class(app(Mailbox::class), app(EmailComposer::class), app(HookRules::class)) extends ApplicationSender
    {
        public function blockedReason(User $user): ?string
        {
            if ($user->name === 'Alice Cassée') {
                throw new RuntimeException('données illisibles');
            }

            return parent::blockedReason($user);
        }
    });

    $this->artisan('stagepilot:morning')
        ->expectsOutputToContain('Alice Cassée : envois du jour non programmés (données illisibles)')
        ->expectsOutputToContain('Bruno Suivant : 0 réponse(s)')
        ->assertSuccessful();

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'données illisibles');
    // the next student still got his summary, the broken one did not
    $digests = collect($mailbox->sent)->pluck('to');
    expect($digests)->toContain($next->email)->not->toContain($broken->email);
});
