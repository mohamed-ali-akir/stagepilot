<?php

use App\Enums\ApplicationStatus;
use App\Enums\ReplyCategory;
use App\Enums\ReplyType;
use App\Enums\SentEmailType;
use App\Jobs\ClassifyReplyJob;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\JobApplication;
use App\Models\Reply;
use App\Services\ApplicationSender;
use App\Services\Mail\IncomingMessage;
use App\Services\Ml\ClassifierException;
use App\Services\Ml\Prediction;
use App\Services\ReplyChecker;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    onAWeekday();
    $this->mailbox = fakeMailbox();
    $this->user = student();
    $make = function (string $name, string $email, ApplicationStatus $status = ApplicationStatus::Sent) {
        $company = Company::factory()->create(['name' => $name, 'email' => $email]);
        $application = JobApplication::factory()->sent(3)->for($this->user)->create(['company_siren' => $company->siren, 'status' => $status]);
        $application->sentEmails()->create(['type' => SentEmailType::Application, 'recipient' => $email, 'message_id' => "<$name@stagepilot.test>", 'sent_at' => now()->subDays(3)]);

        return $application;
    };
    $this->kiwo = $make('Kiwo', 'service.client@kiwo.test');
    $this->divioseo = $make('Divioseo', 'info@divioseo.test', ApplicationStatus::FollowedUp);
    $this->spmi = $make('Spmi', 'info@spmi.test');
    $this->haby = $make('Haby', 'prenom.nom@haby.test');
    $this->refused = $make('Refus', 'x@refus.test', ApplicationStatus::Negative);
    $this->yesterday = Carbon::now()->subDay();
});

it('recognises replies, automatic replies and bounces', function () {
    $this->mailbox->inbox = [
        new IncomingMessage('marie.durand@kiwo.test', 'Re: Candidature stage', $this->yesterday, '<r1@kiwo.test>'),
        new IncomingMessage('info@divioseo.test', 'Réponse automatique : absent', $this->yesterday, '<r2@divioseo.test>', automatic: true),
        new IncomingMessage('mailer-daemon@googlemail.com', 'Delivery Status Notification (Failure)', $this->yesterday, '<r3@google.com>', failedRecipients: ['info@spmi.test']),
        new IncomingMessage('prenom.perso@perso.test', 'Re: Candidature stage', $this->yesterday, '<r4@gmail.com>', references: ['<Haby@stagepilot.test>']),
        new IncomingMessage('boss@refus.test', 'Re: Candidature stage', $this->yesterday, '<r5@refus.test>'),
    ];

    $stats = app(ReplyChecker::class)->check($this->user);

    expect($stats)->toBe(['replies' => 2, 'automatic' => 1, 'bounces' => 1])
        ->and($this->kiwo->refresh()->status)->toBe(ApplicationStatus::ReplyReceived)
        ->and($this->divioseo->refresh()->status)->toBe(ApplicationStatus::FollowedUp)
        ->and($this->divioseo->notes)->toContain('réponse automatique')
        ->and($this->spmi->refresh()->status)->toBe(ApplicationStatus::DoNotContact)
        ->and($this->haby->refresh()->status)->toBe(ApplicationStatus::ReplyReceived, 'reply from a personal address, linked by Message-ID')
        ->and($this->refused->refresh()->status)->toBe(ApplicationStatus::Negative, 'a status set by the student is never changed');
});

it('never takes an email from a public mailbox provider as the reply of a company that uses it', function (string $provider) {
    $company = Company::factory()->create(['name' => 'Plomberie Martin', 'email' => "plomberie.martin@$provider"]);
    $application = JobApplication::factory()->sent(3)->for($this->user)->create(['company_siren' => $company->siren]);
    $this->mailbox->inbox = [new IncomingMessage("quelquun@$provider", 'Re: rien à voir', $this->yesterday, "<x@$provider>")];

    app(ReplyChecker::class)->check($this->user);

    expect($application->refresh()->status)->toBe(ApplicationStatus::Sent)
        ->and($application->replies()->count())->toBe(0);
})->with(['sfr.fr', 'icloud.com', 'yahoo.com', 'live.fr', 'gmx.fr']);

it('sees, in the same check, the reply found by its Message-ID before a second email of the company', function () {
    $this->mailbox->inbox = [
        // linked by the Message-ID of our email (personal address)
        new IncomingMessage('marie.perso@perso.test', 'Re: Candidature stage', $this->yesterday, '<p1@perso.test>', references: ['<Kiwo@stagepilot.test>']),
        // then, same morning, a second email from the company's domain and a delivery error on its address
        new IncomingMessage('rh@kiwo.test', 'Complément', $this->yesterday, '<p2@kiwo.test>'),
        new IncomingMessage('mailer-daemon@googlemail.com', 'Undeliverable', $this->yesterday, '<p3@google.com>', failedRecipients: ['service.client@kiwo.test']),
    ];

    $stats = app(ReplyChecker::class)->check($this->user);

    $this->kiwo->refresh();
    expect($stats)->toBe(['replies' => 1, 'automatic' => 0, 'bounces' => 0])
        ->and($this->kiwo->status)->toBe(ApplicationStatus::ReplyReceived)
        ->and($this->kiwo->notes)->toContain('marie.perso@perso.test')
        ->and($this->kiwo->replies()->count())->toBe(1)
        ->and($this->mailbox->drafts)->toHaveCount(1);
});

it('saves a reply draft to complete, never sends it', function () {
    $this->mailbox->inbox = [new IncomingMessage('marie.durand@kiwo.test', 'Candidature stage', $this->yesterday, '<r1@kiwo.test>')];

    app(ReplyChecker::class)->check($this->user);

    expect($this->mailbox->drafts)->toHaveCount(1)
        ->and($this->mailbox->drafts[0]['to'])->toBe('marie.durand@kiwo.test')
        ->and($this->mailbox->drafts[0]['subject'])->toBe('Re: Candidature stage')
        ->and($this->mailbox->drafts[0]['inReplyTo'])->toBe('<r1@kiwo.test>')
        ->and($this->mailbox->drafts[0]['body'])->toContain('À COMPLÉTER')
        ->and($this->mailbox->sent)->toBe([])
        ->and($this->kiwo->replies()->first()->draft_created)->toBeTrue();
});

it('does nothing twice when run again', function () {
    $this->mailbox->inbox = [new IncomingMessage('info@divioseo.test', 'Out of office', $this->yesterday, '<r2@divioseo.test>', automatic: true)];

    app(ReplyChecker::class)->check($this->user);
    app(ReplyChecker::class)->check($this->user);

    expect($this->divioseo->replies()->count())->toBe(1)
        ->and(substr_count($this->divioseo->refresh()->notes, 'réponse automatique'))->toBe(1);
});

it('does nothing twice when run again, for an automatic reply without a Message-ID', function () {
    $this->mailbox->inbox = [new IncomingMessage('info@divioseo.test', 'Out of office', $this->yesterday, '', automatic: true)];

    $first = app(ReplyChecker::class)->check($this->user);
    $second = app(ReplyChecker::class)->check($this->user);

    expect($first['automatic'])->toBe(1)
        ->and($second['automatic'])->toBe(0)
        ->and($this->divioseo->replies()->count())->toBe(1)
        ->and(substr_count($this->divioseo->refresh()->notes, 'réponse automatique'))->toBe(1);
});

it('ignores old newsletters and delay notices', function () {
    $this->mailbox->inbox = [
        new IncomingMessage('news@kiwo.test', 'Notre newsletter', Carbon::now()->subDays(10), '<n@kiwo.test>'),
        new IncomingMessage('mailer-daemon@googlemail.com', 'Delivery Status Notification (Delay)', $this->yesterday, '<d@google.com>'),
    ];

    app(ReplyChecker::class)->check($this->user);

    expect($this->kiwo->refresh()->status)->toBe(ApplicationStatus::Sent)
        ->and($this->spmi->refresh()->status)->toBe(ApplicationStatus::Sent);
});

it('stops the follow-up once a company has replied', function () {
    $this->travelTo(Carbon::parse('2026-10-20 09:00'));
    $this->mailbox->inbox = [new IncomingMessage('marie@kiwo.test', 'Re: Candidature', Carbon::parse('2026-10-15'), '<r1@kiwo.test>')];

    app(ReplyChecker::class)->check($this->user);
    app(ApplicationSender::class)->scheduleToday($this->user);

    expect($this->mailbox->recipients())->not->toContain('service.client@kiwo.test');
});

it('records the reply type', function () {
    $this->mailbox->inbox = [new IncomingMessage('mailer-daemon@googlemail.com', 'Undeliverable', $this->yesterday, '<b@google.com>', failedRecipients: ['info@spmi.test'])];

    app(ReplyChecker::class)->check($this->user);

    expect($this->spmi->replies()->first()->type)->toBe(ReplyType::Bounce);
});

it('bounds the subject written in the activity log, as in the stored reply', function () {
    $this->mailbox->inbox = [new IncomingMessage('marie.durand@kiwo.test', 'Re: '.str_repeat('x', 100_000), $this->yesterday, '<long@kiwo.test>')];

    app(ReplyChecker::class)->check($this->user);

    expect(mb_strlen(ActivityLog::where('action', 'reply_received')->sole()->details))->toBeLessThanOrEqual(503)
        ->and(mb_strlen(Reply::sole()->subject))->toBe(250);
});

it('stores a Message-ID longer than its column, and still recognises it the next time', function () {
    $longId = '<'.str_repeat('a', 400).'@kiwo.test>';
    $this->mailbox->inbox = [new IncomingMessage('info@divioseo.test', 'Out of office', $this->yesterday, $longId, automatic: true)];

    app(ReplyChecker::class)->check($this->user);
    app(ReplyChecker::class)->check($this->user);

    expect($this->divioseo->replies()->count())->toBe(1)
        ->and(strlen($this->divioseo->replies()->value('message_id')))->toBe(250);
});

it('records one delivery error that lists two addresses of the student', function () {
    $this->mailbox->inbox = [new IncomingMessage('mailer-daemon@googlemail.com', 'Undeliverable', $this->yesterday, '<b2@google.com>', failedRecipients: ['info@spmi.test', 'service.client@kiwo.test'])];

    expect(app(ReplyChecker::class)->check($this->user)['bounces'])->toBe(2)
        ->and($this->spmi->refresh()->status)->toBe(ApplicationStatus::DoNotContact)
        ->and($this->kiwo->refresh()->status)->toBe(ApplicationStatus::DoNotContact);
});

it('records the same email for two students (a company that answers several at once)', function () {
    $other = student();
    $company = $this->kiwo->company;
    $application = JobApplication::factory()->sent(3)->for($other)->create(['company_siren' => $company->siren]);
    $application->sentEmails()->create(['type' => SentEmailType::Application, 'recipient' => $company->email, 'message_id' => '<Kiwo-2@stagepilot.test>', 'sent_at' => now()->subDays(3)]);
    $this->mailbox->inbox = [new IncomingMessage('marie.durand@kiwo.test', 'Re: Vos candidatures', $this->yesterday, '<commune@kiwo.test>')];

    app(ReplyChecker::class)->check($this->user);
    app(ReplyChecker::class)->check($other);

    expect($this->kiwo->refresh()->status)->toBe(ApplicationStatus::ReplyReceived)
        ->and($application->refresh()->status)->toBe(ApplicationStatus::ReplyReceived)
        ->and(Reply::where('message_id', '<commune@kiwo.test>')->count())->toBe(2);
});

it('still refuses the same email twice for one application', function () {
    $this->kiwo->replies()->create(['type' => ReplyType::Reply, 'sender' => 'a@kiwo.test', 'message_id' => '<x@kiwo.test>', 'received_at' => now()]);

    expect(fn () => $this->kiwo->replies()->create(['type' => ReplyType::Reply, 'sender' => 'a@kiwo.test', 'message_id' => '<x@kiwo.test>', 'received_at' => now()]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('can undo the Message-ID migration while no two applications share one, and refuses otherwise', function () {
    // DDL inside the test transaction: only SQLite rolls it back (the MariaDB CI job replays the migration itself)
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('SQLite seulement');
    }
    $migration = require database_path('migrations/2026_11_30_100000_make_reply_message_id_unique_per_application.php');
    $this->kiwo->replies()->create(['type' => ReplyType::Reply, 'sender' => 'a@kiwo.test', 'message_id' => '<x@kiwo.test>', 'received_at' => now()]);

    $migration->down();
    expect(fn () => $this->spmi->replies()->create(['type' => ReplyType::Reply, 'sender' => 'a@spmi.test', 'message_id' => '<x@kiwo.test>', 'received_at' => now()]))
        ->toThrow(UniqueConstraintViolationException::class);

    $migration->up();
    $this->spmi->replies()->create(['type' => ReplyType::Reply, 'sender' => 'a@spmi.test', 'message_id' => '<x@kiwo.test>', 'received_at' => now()]);
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Retour impossible')
        ->and(Reply::count())->toBe(2);
});

it('keeps the text of a reply and of an automatic reply, once', function () {
    $this->mailbox->inbox = [
        new IncomingMessage('marie.durand@kiwo.test', 'Re: Candidature stage', $this->yesterday, '<r1@kiwo.test>', uid: 11),
        new IncomingMessage('info@divioseo.test', 'Réponse automatique : absent', $this->yesterday, '<r2@divioseo.test>', automatic: true, uid: 12),
    ];
    $this->mailbox->bodies = ['<r1@kiwo.test>' => 'Seriez-vous disponible mardi pour un appel ?', '<r2@divioseo.test>' => 'Je suis absente jusqu\'au 20 octobre.'];

    app(ReplyChecker::class)->check($this->user);
    app(ReplyChecker::class)->check($this->user);

    expect($this->kiwo->replies()->value('body'))->toBe('Seriez-vous disponible mardi pour un appel ?')
        ->and($this->divioseo->replies()->value('body'))->toBe('Je suis absente jusqu\'au 20 octobre.')
        ->and($this->mailbox->bodyRequests)->toBe(['<r1@kiwo.test>', '<r2@divioseo.test>']);
});

it('stores an empty text as empty, not as missing', function () {
    $this->mailbox->inbox = [new IncomingMessage('marie.durand@kiwo.test', 'Re: Candidature stage', $this->yesterday, '<r1@kiwo.test>')];

    app(ReplyChecker::class)->check($this->user);

    expect($this->kiwo->replies()->value('body'))->toBe('');
});

it('never downloads the text of an unlinked email nor of a delivery error', function () {
    $this->mailbox->inbox = [
        new IncomingMessage('news@ailleurs.test', 'Notre newsletter', $this->yesterday, '<n1@ailleurs.test>'),
        new IncomingMessage('mailer-daemon@googlemail.com', 'Delivery Status Notification (Failure)', $this->yesterday, '<b1@google.com>', failedRecipients: ['info@spmi.test']),
        new IncomingMessage('boss@refus.test', 'Re: Candidature stage', $this->yesterday, '<r5@refus.test>'),
    ];

    app(ReplyChecker::class)->check($this->user);

    expect($this->mailbox->bodyRequests)->toBe([])
        ->and($this->spmi->replies()->sole()->body)->toBeNull();
});

it('keeps the reply and its status when its text cannot be downloaded', function () {
    $this->mailbox->inbox = [new IncomingMessage('marie.durand@kiwo.test', 'Re: Candidature stage', $this->yesterday, '<r1@kiwo.test>')];
    $this->mailbox->bodyFailure = new RuntimeException('connexion IMAP perdue');

    $stats = app(ReplyChecker::class)->check($this->user);

    expect($stats['replies'])->toBe(1)
        ->and($this->kiwo->refresh()->status)->toBe(ApplicationStatus::ReplyReceived)
        ->and($this->kiwo->replies()->sole()->body)->toBeNull()
        ->and($this->mailbox->drafts)->toHaveCount(1)
        ->and(ActivityLog::where('action', 'body_failed')->where('job_application_id', $this->kiwo->id)->value('details'))->toBe('connexion IMAP perdue');
});

it('can undo and replay the migration of the reply text', function () {
    // DDL inside the test transaction: only SQLite rolls it back
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('SQLite seulement');
    }
    $migration = require database_path('migrations/2026_12_02_100000_add_body_to_replies_table.php');

    $migration->down();
    expect(Schema::hasColumn('replies', 'body'))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumn('replies', 'body'))->toBeTrue();
});

it('queues the classification of a reply and of an automatic reply, never of a bounce', function () {
    Queue::fake();
    $this->mailbox->inbox = [
        new IncomingMessage('marie.durand@kiwo.test', 'Re: Candidature stage', $this->yesterday, '<r1@kiwo.test>'),
        new IncomingMessage('info@divioseo.test', 'Réponse automatique : absent', $this->yesterday, '<r2@divioseo.test>', automatic: true),
        new IncomingMessage('mailer-daemon@googlemail.com', 'Delivery Status Notification (Failure)', $this->yesterday, '<r3@google.com>', failedRecipients: ['info@spmi.test']),
        new IncomingMessage('prenom.nom@haby.test', 'Re: Candidature stage', $this->yesterday, '<r4@haby.test>'),
    ];
    $this->mailbox->bodies = ['<r1@kiwo.test>' => 'Seriez-vous disponible mardi ?', '<r2@divioseo.test>' => 'Absente jusqu\'au 20.', '<r3@google.com>' => 'Adresse introuvable'];

    app(ReplyChecker::class)->check($this->user);

    $queued = Queue::pushed(ClassifyReplyJob::class)->pluck('replyId')->sort()->values()->all();
    // Haby's reply has no text (empty): nothing to classify
    expect($queued)->toBe([$this->kiwo->replies()->value('id'), $this->divioseo->replies()->value('id')]);
});

it('stores the prediction of a new reply, without touching its status', function () {
    $classifier = fakeClassifier(new Prediction(ReplyCategory::Interview, 0.87, 'v-test'));
    $this->mailbox->inbox = [new IncomingMessage('marie.durand@kiwo.test', 'Re: Candidature stage', $this->yesterday, '<r1@kiwo.test>')];
    $this->mailbox->bodies = ['<r1@kiwo.test>' => 'Seriez-vous disponible mardi ?'];

    app(ReplyChecker::class)->check($this->user);

    expect($classifier->texts)->toBe(["Re: Candidature stage\nSeriez-vous disponible mardi ?"])
        ->and($this->kiwo->replies()->sole()->predicted_label)->toBe(ReplyCategory::Interview)
        ->and($this->kiwo->refresh()->status)->toBe(ApplicationStatus::ReplyReceived);
});

it('keeps reading replies when the classification service is down', function () {
    fakeClassifier(failure: new ClassifierException('service de classement injoignable ou trop lent (5 s)'));
    $this->mailbox->inbox = [
        new IncomingMessage('marie.durand@kiwo.test', 'Re: Candidature stage', $this->yesterday, '<r1@kiwo.test>'),
        new IncomingMessage('info@divioseo.test', 'Réponse automatique : absent', $this->yesterday, '<r2@divioseo.test>', automatic: true),
        new IncomingMessage('mailer-daemon@googlemail.com', 'Delivery Status Notification (Failure)', $this->yesterday, '<r3@google.com>', failedRecipients: ['info@spmi.test']),
    ];
    $this->mailbox->bodies = ['<r1@kiwo.test>' => 'Seriez-vous disponible mardi ?', '<r2@divioseo.test>' => 'Absente jusqu\'au 20.'];

    // the "sync" queue of the tests runs the job right away: its failure must not stop the check
    $stats = app(ReplyChecker::class)->check($this->user);

    expect($stats)->toBe(['replies' => 1, 'automatic' => 1, 'bounces' => 1])
        ->and($this->kiwo->refresh()->status)->toBe(ApplicationStatus::ReplyReceived)
        ->and($this->spmi->refresh()->status)->toBe(ApplicationStatus::DoNotContact)
        ->and($this->kiwo->replies()->sole()->body)->toBe('Seriez-vous disponible mardi ?')
        ->and($this->kiwo->replies()->sole()->predicted_label)->toBeNull()
        ->and($this->mailbox->drafts)->toHaveCount(1)
        ->and(ActivityLog::where('action', 'classification_failed')->pluck('job_application_id')->sort()->values()->all())
        ->toBe(collect([$this->kiwo->id, $this->divioseo->id])->sort()->values()->all());
});

it('keeps reading replies, and sends nothing, when ML_SERVICE_URL is plain http outside this computer', function () {
    config(['services.ml.url' => 'http://ml.example.org', 'services.ml.token' => 'jeton-secret']);
    Http::fake();
    $this->mailbox->inbox = [new IncomingMessage('marie.durand@kiwo.test', 'Re: Candidature stage', $this->yesterday, '<r1@kiwo.test>')];
    $this->mailbox->bodies = ['<r1@kiwo.test>' => 'Seriez-vous disponible mardi ?'];

    // the "sync" queue of the tests runs the job right away: classification is off, nothing fails
    $stats = app(ReplyChecker::class)->check($this->user);

    expect($stats)->toBe(['replies' => 1, 'automatic' => 0, 'bounces' => 0])
        ->and($this->kiwo->replies()->sole()->body)->toBe('Seriez-vous disponible mardi ?')
        ->and($this->kiwo->replies()->sole()->predicted_label)->toBeNull()
        ->and(ActivityLog::where('action', 'classification_failed')->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('blocks the company for every student once a second student gets an invalid address there', function () {
    $other = student();
    JobApplication::factory()->for($other)->create(['company_siren' => $this->spmi->company_siren, 'status' => ApplicationStatus::DoNotContact]);
    $this->mailbox->inbox = [
        new IncomingMessage('mailer-daemon@googlemail.com', 'Delivery Status Notification (Failure)', $this->yesterday, '<r3@google.com>', failedRecipients: ['info@spmi.test']),
    ];

    app(ReplyChecker::class)->check($this->user);

    expect($this->spmi->refresh()->status)->toBe(ApplicationStatus::DoNotContact)
        ->and($this->spmi->company->refresh()->blocked)->toBeTrue();
});
