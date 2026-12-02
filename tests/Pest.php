<?php

use App\Models\Experience;
use App\Models\Profile;
use App\Models\Skill;
use App\Models\User;
use App\Services\Hooks\HookGenerator;
use App\Services\Hooks\HookProposal;
use App\Services\Mail\Mailbox;
use App\Services\Ml\Prediction;
use App\Services\Ml\ReplyClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeHookGenerator;
use Tests\Support\FakeMailbox;
use Tests\Support\FakeReplyClassifier;
use Tests\TestCase;

// Feature tests: the Laravel application (tests/TestCase.php, fake DNS) and an empty database for each test.
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * A student who completed the questionnaire: profile, one team experience, one skill, Gmail app password.
 */
function student(array $profile = []): User
{
    $user = User::factory()->create(['gmail_app_password' => 'abcdefghijklmnop']);
    Profile::factory()->for($user)->create($profile);
    Experience::factory()->for($user)->create();
    $skill = Skill::firstOrCreate(['name' => 'Laravel']);
    $user->skills()->attach($skill, ['level' => 'good']);

    return $user->fresh(['profile.program', 'experiences', 'skills']);
}

/** Replaces Gmail by a fake for the whole test. */
function fakeMailbox(): FakeMailbox
{
    $fake = new FakeMailbox;
    app()->instance(Mailbox::class, $fake);

    return $fake;
}

/** Replaces Claude by a fake answer for the whole test. */
function fakeClaude(HookProposal|string|null $answer = null): FakeHookGenerator
{
    $fake = new FakeHookGenerator($answer);
    app()->instance(HookGenerator::class, $fake);

    return $fake;
}

/** Replaces the ML service by a fake for the whole test. */
function fakeClassifier(?Prediction $prediction = null, ?Throwable $failure = null): FakeReplyClassifier
{
    $fake = new FakeReplyClassifier($prediction, $failure);
    app()->instance(ReplyClassifier::class, $fake);

    return $fake;
}

/** A weekday morning far from holidays, so that sending is allowed. */
function onAWeekday(): void
{
    test()->travelTo(Carbon::parse('2026-10-13 09:00'));
}
