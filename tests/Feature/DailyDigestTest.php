<?php

use App\Enums\ApplicationStatus;
use App\Models\JobApplication;
use App\Services\DailyDigest;

beforeEach(function () {
    $this->mailbox = fakeMailbox();
    $this->user = student();
});

it('sums up the replies, the day\'s emails and the applications by stage', function () {
    JobApplication::factory()->for($this->user)->create(['status' => ApplicationStatus::PendingReview, 'hook' => 'Une accroche à relire.']);
    JobApplication::factory()->for($this->user)->create(['status' => ApplicationStatus::PendingReview, 'hook_error' => 'texte du site vide']);
    // found this morning, hook not written yet: nothing to review on the page
    JobApplication::factory()->count(3)->for($this->user)->create(['status' => ApplicationStatus::PendingReview]);
    JobApplication::factory()->for($this->user)->create(['status' => ApplicationStatus::Interview]);

    $text = app(DailyDigest::class)->build($this->user, ['replies' => 1, 'bounces' => 2, 'automatic' => 0], 4, null);

    expect($text)->toContain('1 réponse(s) reçue(s)')
        ->toContain('2 adresse(s) invalide(s)')
        ->not->toContain('réponse(s) automatique(s)')
        ->toContain('4 mail(s) programmé(s)')
        ->toContain('À valider : 2')
        ->toContain('Entretiens : 1')
        ->toContain(route('dashboard'));
});

it('says why nothing is sent today', function () {
    $text = app(DailyDigest::class)->build($this->user, ['replies' => 0, 'bounces' => 0, 'automatic' => 0], 0, 'envois en pause');

    expect($text)->toContain("Pas d'envoi aujourd'hui : envois en pause.")->not->toContain('programmé');
});

it('emails the summary to the student, with the number of replies in the subject', function () {
    app(DailyDigest::class)->send($this->user, ['replies' => 3, 'bounces' => 0, 'automatic' => 0], 0, null);

    expect($this->mailbox->sent)->toHaveCount(1)
        ->and($this->mailbox->sent[0]['to'])->toBe($this->user->email)
        ->and($this->mailbox->sent[0]['subject'])->toContain('3 réponse(s) à lire');
});

it('sends nothing to an account that cannot send emails', function () {
    $this->user->forceFill(['gmail_app_password' => null])->save();

    app(DailyDigest::class)->send($this->user->fresh(), ['replies' => 0, 'bounces' => 0, 'automatic' => 0], 0, null);

    expect($this->mailbox->sent)->toBeEmpty();
});
