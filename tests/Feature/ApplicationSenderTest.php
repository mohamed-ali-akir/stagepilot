<?php

use App\Enums\ApplicationStatus;
use App\Enums\SentEmailType;
use App\Jobs\SendApplicationJob;
use App\Models\Company;
use App\Models\JobApplication;
use App\Models\SentEmail;
use App\Services\ApplicationSender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    onAWeekday();
    $this->mailbox = fakeMailbox();
    $this->user = student();
});

function readyApplications($user, int $count, array $attributes = []): Collection
{
    return JobApplication::factory()->count($count)->ready()->for($user)->create($attributes);
}

it('sends ready applications and marks them sent', function () {
    $applications = readyApplications($this->user, 3);

    expect(app(ApplicationSender::class)->scheduleToday($this->user))->toBe(3)
        ->and($this->mailbox->recipients())->toHaveCount(3);
    foreach ($applications as $application) {
        expect($application->refresh()->status)->toBe(ApplicationStatus::Sent)
            ->and($application->sentEmails()->count())->toBe(1);
    }
});

it('never sends the same application twice', function () {
    readyApplications($this->user, 2);
    app(ApplicationSender::class)->scheduleToday($this->user);
    app(ApplicationSender::class)->scheduleToday($this->user);

    expect($this->mailbox->recipients())->toHaveCount(2);
});

it('queues the same email once while it waits in the queue', function () {
    Queue::fake();
    readyApplications($this->user, 2);

    expect(app(ApplicationSender::class)->scheduleToday($this->user))->toBe(2)
        // already waiting in the queue: nothing queued again, and the count says so
        ->and(app(ApplicationSender::class)->scheduleToday($this->user))->toBe(0);

    Queue::assertPushed(SendApplicationJob::class, 2);
});

it('sends nothing while another sender holds the same application', function () {
    $application = readyApplications($this->user, 1)->first();
    $other = Cache::lock('send-application:'.$application->id, 120);
    $other->get();

    expect(app(ApplicationSender::class)->send($application, SentEmailType::Application))->toBe('envoi déjà en cours')
        ->and($this->mailbox->sent)->toBe([])
        ->and($application->refresh()->status)->toBe(ApplicationStatus::Ready);

    $other->release();
    expect(app(ApplicationSender::class)->send($application, SentEmailType::Application))->toBeNull();
});

it('does not send again an application sent by another worker since it was read', function () {
    $application = readyApplications($this->user, 1)->first();
    $stale = JobApplication::find($application->id);
    app(ApplicationSender::class)->send($application, SentEmailType::Application);

    expect(app(ApplicationSender::class)->send($stale, SentEmailType::Application))->not->toBeNull()
        ->and($this->mailbox->recipients())->toHaveCount(1);
});

it('writes the hook, the CV and a unique Message-ID in each email', function () {
    Storage::fake('local');
    Storage::disk('local')->put('cvs/cv-1.pdf', '%PDF-1.4');
    $application = readyApplications($this->user, 1)->first();
    $this->user->profile->update(['cv_path' => 'cvs/cv-1.pdf']);

    app(ApplicationSender::class)->send($application, SentEmailType::Application);

    $email = $this->mailbox->sent[0];
    expect($email['body'])->toContain($application->hook)
        ->and($email['body'])->toContain($this->user->profile->phone)
        ->and($email['body'])->not->toContain('{')
        ->and($email['attachment'])->toEndWith('cv-1.pdf')
        ->and(SentEmail::first()->message_id)->toBe($email['messageId']);
});

it('never sends an application without its CV when the file is missing', function () {
    Storage::fake('local');
    $application = readyApplications($this->user, 1)->first();
    $this->user->profile->update(['cv_path' => 'cvs/cv-1.pdf']);

    expect(app(ApplicationSender::class)->send($application, SentEmailType::Application))->toContain('CV introuvable')
        ->and($this->mailbox->sent)->toBe([])
        ->and($application->refresh()->status)->toBe(ApplicationStatus::Ready);
});

it('respects the daily quota over several runs', function () {
    $this->user->profile->update(['daily_quota' => 5]);
    readyApplications($this->user, 12);

    app(ApplicationSender::class)->scheduleToday($this->user);
    app(ApplicationSender::class)->scheduleToday($this->user);

    expect($this->mailbox->recipients())->toHaveCount(5);
});

it('caps the quota at 20 even if the profile says more', function () {
    $this->user->profile->update(['daily_quota' => 50]);

    expect(app(ApplicationSender::class)->remainingQuota($this->user->fresh('profile')))->toBe(20);
});

it('sends nothing when paused, on weekends, on holidays or once the internship is found', function (Closure $setup) {
    readyApplications($this->user, 2);
    $setup($this->user);

    expect(app(ApplicationSender::class)->scheduleToday($this->user->fresh('profile')))->toBe(0)
        ->and($this->mailbox->sent)->toBe([]);
})->with([
    'paused' => [fn ($u) => $u->profile->update(['paused' => true])],
    'weekend' => [fn ($u) => test()->travelTo(Carbon::parse('2026-10-17 09:00'))],
    'holiday' => [fn ($u) => test()->travelTo(Carbon::parse('2026-11-11 09:00'))],
    'internship found' => [fn ($u) => JobApplication::factory()->for($u)->create(['status' => ApplicationStatus::InternshipSecured])],
    'no Gmail password' => [fn ($u) => $u->forceFill(['gmail_app_password' => null])->save()],
    'too close to the internship' => [fn ($u) => $u->profile->update(['internship_start' => now()->addDays(10)])],
]);

it('knows the holidays of the years after the old hand-written list', function () {
    $this->user->profile->update(['internship_start' => '2029-01-15']);
    $sender = app(ApplicationSender::class);

    $this->travelTo(Carbon::parse('2028-04-17 09:00')); // Easter Monday 2028
    expect($sender->blockedReason($this->user->fresh('profile')))->toBe('jour férié');

    $this->travelTo(Carbon::parse('2028-04-18 09:00'));
    expect($sender->blockedReason($this->user->fresh('profile')))->toBeNull();
});

it('re-checks the hook right before sending', function () {
    readyApplications($this->user, 1, ['hook' => 'Vous êtes le leader incontournable du secteur et je rêve d\'y travailler un jour.']);

    expect(app(ApplicationSender::class)->scheduleToday($this->user))->toBe(0);
});

it('waits one night before sending an automatic hook', function () {
    $application = readyApplications($this->user, 1, ['approved_at' => null])->first();

    expect(app(ApplicationSender::class)->scheduleToday($this->user))->toBe(0);

    $this->travelTo(Carbon::parse('2026-10-14 09:00'));
    expect(app(ApplicationSender::class)->scheduleToday($this->user))->toBe(1)
        ->and($application->refresh()->status)->toBe(ApplicationStatus::Sent);
});

it('limits each company to 2 applications per month for all students', function () {
    $company = Company::factory()->create();
    foreach ([student(), student()] as $other) {
        JobApplication::factory()->sent(3)->for($other)->create(['company_siren' => $company->siren]);
    }
    readyApplications($this->user, 1, ['company_siren' => $company->siren]);

    expect(app(ApplicationSender::class)->scheduleToday($this->user))->toBe(0);
});

it('sends one follow-up after 7 days, then never again', function () {
    $old = JobApplication::factory()->sent(7)->for($this->user)->create();
    JobApplication::factory()->sent(6)->for($this->user)->create();

    app(ApplicationSender::class)->scheduleToday($this->user);
    expect($this->mailbox->sent)->toHaveCount(1)
        ->and($this->mailbox->sent[0]['subject'])->toStartWith('Re:')
        ->and($this->mailbox->sent[0]['body'])->toContain($old->sent_at->format('d/m/Y'))
        ->and($old->refresh()->status)->toBe(ApplicationStatus::FollowedUp);

    $this->travelTo(Carbon::parse('2026-10-20 09:00'));
    app(ApplicationSender::class)->scheduleToday($this->user);
    expect(SentEmail::where('job_application_id', $old->id)->count())->toBe(1, 'one follow-up only');
});

it('sends the follow-up in the thread of the first email (In-Reply-To), never the first email itself', function () {
    $old = JobApplication::factory()->sent(7)->for($this->user)->create();
    $old->sentEmails()->create(['type' => SentEmailType::Application, 'recipient' => $old->company->email,
        'message_id' => '<premier@gmail.com>', 'sent_at' => $old->sent_at]);
    $ready = readyApplications($this->user, 1)->first();

    app(ApplicationSender::class)->send($old->fresh(), SentEmailType::FollowUp);
    app(ApplicationSender::class)->send($ready, SentEmailType::Application);

    expect($this->mailbox->sent[0]['inReplyTo'])->toBe('<premier@gmail.com>')
        ->and($this->mailbox->sent[1]['inReplyTo'])->toBeNull();
});

it('does not send a queued follow-up once the company is set to « do not contact »', function () {
    $old = JobApplication::factory()->sent(7)->for($this->user)->create();
    // queued in the morning, the company is blocked before the job runs
    $old->company->update(['blocked' => true]);

    expect(app(ApplicationSender::class)->send($old->fresh(), SentEmailType::FollowUp))->toBe('entreprise bloquée')
        ->and($this->mailbox->sent)->toBe([])
        ->and($old->refresh()->status)->toBe(ApplicationStatus::Sent);
});

it('keeps the application ready and notes the error when Gmail refuses', function () {
    $application = readyApplications($this->user, 1)->first();
    $this->mailbox->refused = [$application->company->email];

    expect(app(ApplicationSender::class)->send($application, SentEmailType::Application))->toContain('erreur Gmail')
        ->and($application->refresh()->status)->toBe(ApplicationStatus::Ready)
        ->and($application->notes)->toContain('envoi refusé');
});

it('lists the day\'s emails with the same number of queries for 2 or 12 applications (no N+1)', function () {
    $queries = function (int $count) {
        $user = student();
        readyApplications($user, $count);
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(app(ApplicationSender::class)->dueTasks($user))->toHaveCount($count);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queries(12))->toBe($queries(2));
});
