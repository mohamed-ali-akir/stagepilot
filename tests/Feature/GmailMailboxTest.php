<?php

use App\Models\User;
use App\Services\Mail\GmailMailbox;
use App\Services\Mail\IncomingMessage;
use Illuminate\Support\Carbon;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Header;
use Webklex\PHPIMAP\IMAP;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Query\WhereQuery;
use Webklex\PHPIMAP\Support\MessageCollection;

// Reading the mailbox must stay bounded: a full mailbox, or a delivery error that carries the original email
// and its CV, must never fill the memory of the worker.

/** A Gmail mailbox whose IMAP client is a fake: the query is recorded, the messages come from the list. */
function mailboxWithImap(array $messages, ?WhereQuery &$query = null): GmailMailbox
{
    $query = Mockery::mock(WhereQuery::class);
    foreach (['setSequence', 'whereSince', 'leaveUnread', 'setFetchBody', 'setFetchOrderDesc', 'limit'] as $method) {
        $query->shouldReceive($method)->andReturnSelf();
    }
    $query->shouldReceive('get')->andReturn(new MessageCollection($messages));
    $query->shouldReceive('getMessageByUid')->andReturnUsing(
        fn (int $uid) => collect($messages)->first(fn ($m) => $m->getSequenceId() === $uid) ?? throw new RuntimeException('UID inconnu'),
    );
    $folder = Mockery::mock(Folder::class);
    $folder->shouldReceive('query')->andReturn($query);
    $client = Mockery::mock(Client::class);
    $client->shouldReceive('getFolderByPath')->with('INBOX')->andReturn($folder);
    $client->shouldReceive('disconnect')->once()->andReturnSelf();

    return new class($client) extends GmailMailbox
    {
        public function __construct(private Client $client) {}

        protected function imap(string $email, string $appPassword): Client
        {
            return $this->client;
        }
    };
}

/** A message whose headers only were downloaded: its size and its body can be asked for later. */
function imapMessage(array $headers, int $size = 5_000, string $body = '', int $uid = 1, string $html = ''): Message
{
    $raw = '';
    foreach ($headers as $name => $value) {
        $raw .= "$name: $value\r\n";
    }
    $header = Mockery::mock(Header::class);
    $header->raw = $raw;
    $message = Mockery::mock(Message::class);
    $message->shouldReceive('getHeader')->andReturn($header);
    $message->shouldReceive('get')->with('size')->andReturn($size);
    $message->shouldReceive('parseBody')->andReturnSelf();
    $message->shouldReceive('getTextBody')->andReturn($body);
    $message->shouldReceive('getHTMLBody')->andReturn($html);
    $message->shouldReceive('getSequenceId')->andReturn($uid);

    return $message;
}

function readMailbox(GmailMailbox $mailbox): array
{
    return $mailbox->messagesSince(User::factory()->create(), Carbon::parse('2026-10-01'));
}

/** The reply below ($reply) as read from the mailbox, with its UID. */
function incomingReply(int $uid): IncomingMessage
{
    return new IncomingMessage('marie.durand@kiwo.test', 'Re: Candidature stage', Carbon::parse('2026-10-13 10:00'), '<r1@kiwo.test>', uid: $uid);
}

function bounceHeaders(array $extra = []): array
{
    return ['From' => 'Mail Delivery System <MAILER-DAEMON@mx.spmi.test>', 'Subject' => 'Undelivered Mail Returned to Sender',
        'Date' => 'Tue, 13 Oct 2026 09:10:00 +0200', 'Message-ID' => '<b1@mx.spmi.test>'] + $extra;
}

$reply = ['From' => 'Marie Durand <marie.durand@kiwo.test>', 'Subject' => 'Re: Candidature stage',
    'Date' => 'Tue, 13 Oct 2026 10:00:00 +0200', 'Message-ID' => '<r1@kiwo.test>'];

it('asks IMAP for the headers of the most recent messages only', function () {
    readMailbox(mailboxWithImap([], $query));

    $query->shouldHaveReceived('setFetchBody')->once()->with(false);
    $query->shouldHaveReceived('setSequence')->once()->with(IMAP::ST_UID);
    $query->shouldHaveReceived('setFetchOrderDesc')->once();
    $query->shouldHaveReceived('limit')->once()->with(GmailMailbox::MAX_MESSAGES);
});

it('never downloads the body of an ordinary email', function () use ($reply) {
    $message = imapMessage($reply);

    $messages = readMailbox(mailboxWithImap([$message]));

    expect($messages)->toHaveCount(1)
        ->and($messages[0]->from)->toBe('marie.durand@kiwo.test');
    $message->shouldNotHaveReceived('parseBody');
    $message->shouldNotHaveReceived('get');
});

it('reads the refused address in the body of a small delivery error', function () {
    $message = imapMessage(bounceHeaders(), body: "<info@spmi.test>: host mx.spmi.test said: 550 5.1.1 User unknown\r\n");

    $messages = readMailbox(mailboxWithImap([$message]));

    expect($messages[0]->failedRecipients)->toBe(['info@spmi.test']);
    $message->shouldHaveReceived('parseBody')->once();
});

it('does not download a delivery error that is too big', function () {
    $message = imapMessage(bounceHeaders(), size: GmailMailbox::MAX_BOUNCE_BYTES + 1, body: '<info@spmi.test>: 550 User unknown');

    $messages = readMailbox(mailboxWithImap([$message]));

    expect($messages[0]->failedRecipients)->toBe([]);
    $message->shouldNotHaveReceived('parseBody');
});

it('reads the X-Failed-Recipients header without downloading the body', function () {
    $message = imapMessage(bounceHeaders(['X-Failed-Recipients' => 'Info@spmi.test']));

    $messages = readMailbox(mailboxWithImap([$message]));

    expect($messages[0]->failedRecipients)->toBe(['info@spmi.test']);
    $message->shouldNotHaveReceived('parseBody');
});

it('does not download the body of a delay notice', function () {
    $message = imapMessage(['Subject' => 'Delivery Status Notification (Delay)'] + bounceHeaders());

    $messages = readMailbox(mailboxWithImap([$message]));

    expect($messages[0]->failedRecipients)->toBe([]);
    $message->shouldNotHaveReceived('parseBody');
});

it('gives the messages from the oldest, as they were read from the most recent', function () use ($reply) {
    $newest = imapMessage(['Subject' => 'Re: Relance'] + $reply);
    $oldest = imapMessage(['Subject' => 'Re: Candidature'] + $reply);

    $messages = readMailbox(mailboxWithImap([$newest, $oldest]));

    expect(array_map(fn ($m) => $m->subject, $messages))->toBe(['Re: Candidature', 'Re: Relance']);
});

it('reads the headers whatever their case', function () {
    $message = imapMessage(['FROM' => 'Marie <marie.durand@kiwo.test>', 'subject' => 'Absente', 'Date' => 'Tue, 13 Oct 2026 10:00:00 +0200',
        'Message-Id' => '<r9@kiwo.test>', 'In-reply-to' => '<Kiwo@stagepilot.test>', 'auto-submitted' => 'auto-replied']);

    $read = readMailbox(mailboxWithImap([$message]))[0];

    expect($read->from)->toBe('marie.durand@kiwo.test')
        ->and($read->messageId)->toBe('<r9@kiwo.test>')
        ->and($read->references)->toBe(['<Kiwo@stagepilot.test>'])
        ->and($read->automatic)->toBeTrue();
});

it('gives the date of a reply in the time zone of the site, whatever the sender\'s', function () use ($reply) {
    // 10:00 in New York (UTC-4) is 16:00 in Paris; the date is stored without its offset
    $message = imapMessage(['Date' => 'Tue, 13 Oct 2026 10:00:00 -0400'] + $reply);

    $date = readMailbox(mailboxWithImap([$message]))[0]->date;

    expect($date->format('Y-m-d H:i'))->toBe('2026-10-13 16:00')
        ->and($date->getTimezone()->getName())->toBe('Europe/Paris');
});

it('gives each message its IMAP UID, to download its text later', function () use ($reply) {
    $messages = readMailbox(mailboxWithImap([imapMessage($reply, uid: 4242)]));

    expect($messages[0]->uid)->toBe(4242);
});

it('downloads the text of a reply by its UID, quoted part removed', function () use ($reply) {
    $message = imapMessage($reply, uid: 7, body: "Pouvez-vous venir mardi ?\r\n\r\nLe lun. 12 oct. 2026, Léo Martin <leo.martin@exemple.test> a écrit :\r\n> Madame, Monsieur,");
    $mailbox = mailboxWithImap([$message], $query);

    $text = $mailbox->fetchBody(User::factory()->create(), incomingReply(7));

    expect($text)->toBe('Pouvez-vous venir mardi ?');
    $query->shouldHaveReceived('setSequence')->once()->with(IMAP::ST_UID);
    $query->shouldHaveReceived('getMessageByUid')->once()->with(7);
    $message->shouldHaveReceived('parseBody')->once();
});

it('reads the HTML text when a reply has no plain text', function () use ($reply) {
    $message = imapMessage($reply, html: '<div>Le poste est pourvu,&nbsp;d&eacute;sol&eacute;s.</div><blockquote>Madame, Monsieur,</blockquote>');

    $text = mailboxWithImap([$message])->fetchBody(User::factory()->create(), incomingReply(1));

    expect($text)->toBe('Le poste est pourvu, désolés.');
});

it('does not download a reply that is too big', function () use ($reply) {
    $message = imapMessage($reply, size: GmailMailbox::MAX_BODY_BYTES + 1, body: 'Merci pour votre candidature.');

    $text = mailboxWithImap([$message])->fetchBody(User::factory()->create(), incomingReply(1));

    expect($text)->toBe('');
    $message->shouldNotHaveReceived('parseBody');
});

it('never gives the text of another email when the UID changed', function () use ($reply) {
    $other = imapMessage(['Message-ID' => '<autre@ailleurs.test>'] + $reply, body: 'Un autre mail, personnel.');

    expect(fn () => mailboxWithImap([$other])->fetchBody(User::factory()->create(), incomingReply(1)))
        ->toThrow(RuntimeException::class, 'le message a changé');
    $other->shouldNotHaveReceived('parseBody');
});

it('refuses to download the text of a reply without Message-ID, before connecting', function () {
    $incoming = incomingReply(1);
    $incoming->messageId = '';

    // no IMAP double: the refusal must come before any connection to Gmail
    expect(fn () => (new GmailMailbox)->fetchBody(User::factory()->create(), $incoming))
        ->toThrow(RuntimeException::class, 'sans Message-ID');
});

it('refuses to send without the attachment asked for, before connecting', function () {
    // no SMTP double: the refusal must come before any connection to Gmail
    expect(fn () => (new GmailMailbox)->send(User::factory()->create(), 'rh@kiwo.test', 'Candidature', 'Bonjour', '/nulle/part/cv-1.pdf', '<id@gmail.com>'))
        ->toThrow(RuntimeException::class, 'Pièce jointe introuvable');
});

it('never downloads a text for the demo account', function () {
    $demo = User::factory()->create(['is_demo' => true]);

    expect(fn () => (new GmailMailbox)->fetchBody($demo, incomingReply(1)))->toThrow(LogicException::class);
});

it('puts In-Reply-To and References on a follow-up only', function () {
    $mailbox = new class extends GmailMailbox
    {
        public function build(?string $inReplyTo): string
        {
            return $this->message(User::factory()->make(), 'rh@kiwo.test', 'Re: Candidature', 'Bonjour', '<relance@gmail.com>', $inReplyTo)
                ->getHeaders()->toString();
        }
    };

    expect($mailbox->build('<premier@gmail.com>'))
        ->toContain('Message-ID: <relance@gmail.com>')
        ->toContain('In-Reply-To: <premier@gmail.com>')
        ->toContain('References: <premier@gmail.com>')
        ->and($mailbox->build(null))->not->toContain('In-Reply-To')->not->toContain('References');
});
