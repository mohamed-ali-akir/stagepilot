<?php

use App\Enums\ApplicationStatus;
use App\Enums\ReplyType;
use App\Livewire\Applications;
use App\Livewire\Dashboard;
use App\Livewire\Review;
use App\Models\ActivityLog;
use App\Models\JobApplication;
use App\Models\User;
use App\Services\Mail\GmailMailbox;
use Livewire\Livewire;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/**
 * Points checked by the security audit and found sound (docs/SECURITY_AUDIT.md, « Points vérifiés »).
 * These tests passed before the audit: they are here so that the defences cannot disappear unnoticed.
 */
beforeEach(function () {
    $this->me = student();
    $this->other = JobApplication::factory()->sent()->for(student())->create();
});

describe('access control (IDOR) in the Livewire screens', function () {
    it('never opens the details of another student\'s application', function () {
        Livewire::actingAs($this->me)->test(Applications::class)
            ->call('show', $this->other->id)
            ->assertSet('selectedId', $this->other->id)
            ->assertDontSee($this->other->company->name);
    });

    it('never opens it through the public property either, which the browser can change', function () {
        Livewire::actingAs($this->me)->test(Applications::class)
            ->set('selectedId', $this->other->id)
            ->assertDontSee($this->other->company->name);
    });

    it('never changes the status of another student\'s application', function () {
        Livewire::actingAs($this->me)->test(Applications::class)
            ->call('setStatus', $this->other->id, 'negative')
            ->assertStatus(404);

        expect($this->other->refresh()->status)->toBe(ApplicationStatus::Sent);
    });

    it('never edits or discards another student\'s hook', function (string $action) {
        $pending = JobApplication::factory()->for(student())->create(['hook' => 'Une accroche à relire.']);

        Livewire::actingAs($this->me)->test(Review::class)->call($action, $pending->id)->assertStatus(404);

        expect($pending->refresh()->status)->toBe(ApplicationStatus::PendingReview);
    })->with(['edit', 'discard']);

    it('never shows the activity of another student on the dashboard', function () {
        ActivityLog::record($this->other->user, 'application_sent', 'secret-de-l-autre@exemple.test', $this->other);

        Livewire::actingAs($this->me)->test(Dashboard::class)->assertDontSee('secret-de-l-autre@exemple.test');
    });
});

describe('injections', function () {
    it('shows the subject of a reply as text, never as HTML (stored XSS from an incoming email)', function () {
        $mine = JobApplication::factory()->sent()->for($this->me)->create(['status' => ApplicationStatus::ReplyReceived]);
        $mine->replies()->create([
            'type' => ReplyType::Reply, 'sender' => 'rh@exemple.test', 'received_at' => now(),
            'subject' => '<script>alert(1)</script><img src=x onerror=alert(2)>', 'message_id' => '<1@exemple.test>',
        ]);

        Livewire::actingAs($this->me)->test(Applications::class)
            ->call('show', $mine->id)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x onerror=alert(2)>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    });

    it('treats a search as text, never as SQL', function () {
        $mine = JobApplication::factory()->sent()->for($this->me)->create();

        Livewire::actingAs($this->me)->test(Applications::class)
            ->assertSee($mine->company->name)
            ->set('search', "' OR 1=1 -- ")
            ->assertDontSee($mine->company->name);

        $this->actingAs($this->me)->getJson('/api/v1/applications?search='.urlencode("' OR '1'='1"))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    });

    it('never lets a line break in a name or a subject add a header to an email', function () {
        $sent = null;
        $mailbox = new class($sent) extends GmailMailbox
        {
            public function __construct(public ?SentMessage &$sent) {}

            protected function smtpTransport(string $email, string $appPassword): EsmtpTransport
            {
                return new class($this->sent) extends EsmtpTransport
                {
                    public function __construct(private ?SentMessage &$captured)
                    {
                        parent::__construct('localhost');
                    }

                    // nothing leaves the test: the message Symfony would send is kept instead
                    protected function doSend(SentMessage $message): void
                    {
                        $this->captured = $message;
                    }
                };
            }
        };
        $this->me->name = "Camille\r\nBcc: pirate@exemple.test";

        $mailbox->send($this->me, 'rh@entreprise.test', "Candidature\r\nBcc: pirate2@exemple.test", 'Bonjour', null, '<id@exemple.test>');

        expect($sent)->not->toBeNull();
        $recipients = array_map(fn ($address) => $address->getAddress(), $sent->getEnvelope()->getRecipients());
        [$headers] = explode("\r\n\r\n", $sent->toString(), 2);
        expect($recipients)->toBe(['rh@entreprise.test'])
            ->and($headers)->not->toMatch('/^Bcc:/mi');
    });
});

describe('mass assignment', function () {
    it('never lets a form set the protected columns of an account', function () {
        $user = (new User)->fill([
            'name' => 'Camille', 'email' => 'camille@exemple.test', 'password' => 'secret',
            'is_demo' => true, 'email_verified_at' => now(), 'gmail_app_password' => 'abcdefghijklmnop', 'id' => 1,
        ]);

        expect($user->is_demo)->toBeFalse()
            ->and($user->email_verified_at)->toBeNull()
            ->and($user->gmail_app_password)->toBeNull()
            ->and($user->id)->toBeNull();
    });

    it('never puts the Gmail password or the two-factor secret in a JSON answer', function () {
        $json = $this->me->forceFill(['two_factor_secret' => 'secret-2fa'])->toJson();

        expect($json)->not->toContain('abcdefghijklmnop')->not->toContain('secret-2fa')->not->toContain('gmail_app_password');
    });

    it('stores the Gmail password encrypted', function () {
        $stored = DB::table('users')->where('id', $this->me->id)->value('gmail_app_password');

        expect($stored)->not->toBe('abcdefghijklmnop')
            ->and(decrypt($stored, false))->toBe('abcdefghijklmnop');
    });
});
