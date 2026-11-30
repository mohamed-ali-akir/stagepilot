<?php

use App\Models\User;
use App\Services\Mail\GmailMailbox;
use Illuminate\Support\Carbon;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Header;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Query\WhereQuery;
use Webklex\PHPIMAP\Support\MessageCollection;

// Reading the mailbox must stay bounded: a full mailbox, or a delivery error that carries the original email
// and its CV, must never fill the memory of the worker.

/** A Gmail mailbox whose IMAP client is a fake: the query is recorded, the messages come from the list. */
function mailboxWithImap(array $messages, ?WhereQuery &$query = null): GmailMailbox
{
    $query = Mockery::mock(WhereQuery::class);
    foreach (['whereSince', 'leaveUnread', 'setFetchBody', 'setFetchOrderDesc', 'limit'] as $method) {
        $query->shouldReceive($method)->andReturnSelf();
    }
    $query->shouldReceive('get')->andReturn(new MessageCollection($messages));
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
function imapMessage(array $headers, int $size = 5_000, string $body = ''): Message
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

    return $message;
}

function readMailbox(GmailMailbox $mailbox): array
{
    return $mailbox->messagesSince(User::factory()->create(), Carbon::parse('2026-10-01'));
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
