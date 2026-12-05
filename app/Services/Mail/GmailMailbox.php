<?php

namespace App\Services\Mail;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\IMAP;
use Webklex\PHPIMAP\Message;

/**
 * Gmail with the student's app password: SMTP to send, IMAP (read-only) to read replies and save drafts.
 */
class GmailMailbox implements Mailbox
{
    /** The mailbox is read from the most recent message: beyond this number, older messages are not read. */
    public const MAX_MESSAGES = 300;

    /** A delivery error bigger than this (original email and CV attached...) is not downloaded. */
    public const MAX_BOUNCE_BYTES = 1_000_000;

    /** A reply bigger than this (attachments...) is not downloaded: its text is stored as ''. */
    public const MAX_BODY_BYTES = 500_000;

    private const EMAIL = '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/';

    public function send(User $user, string $to, string $subject, string $body, ?string $attachmentPath, string $messageId, ?string $inReplyTo = null): void
    {
        $this->refuseDemo($user);
        // a CV that was asked for but is missing: refused before connecting, never sent without it
        if ($attachmentPath !== null && $attachmentPath !== '' && ! is_file($attachmentPath)) {
            throw new \RuntimeException('Pièce jointe introuvable : '.basename($attachmentPath));
        }
        $email = $this->message($user, $to, $subject, $body, $messageId, $inReplyTo);
        if ($attachmentPath) {
            $email->attachFromPath($attachmentPath, basename($attachmentPath), 'application/pdf');
        }

        $this->mailer($user->email, (string) $user->gmail_app_password)->send($email);
    }

    public function messagesSince(User $user, CarbonInterface $since): array
    {
        $this->refuseDemo($user);
        $client = $this->imap($user->email, (string) $user->gmail_app_password);
        $messages = [];
        try {
            $inbox = $client->getFolderByPath('INBOX');
            // Headers only, for the MAX_MESSAGES most recent messages: the body is downloaded later, and only for
            // a delivery error that needs it (see toIncoming()) or a reply linked to an application (fetchBody()).
            // Without these limits, a full mailbox could fill the memory of the worker.
            // Messages are numbered by UID, which stays the same between two connections (fetchBody()).
            $found = $inbox->query()->setSequence(IMAP::ST_UID)->whereSince($since->copy()->subDay())->leaveUnread()
                ->setFetchBody(false)->setFetchOrderDesc()->limit(self::MAX_MESSAGES)->get();
            foreach ($found as $message) {
                $messages[] = $this->toIncoming($message);
            }
        } finally {
            $client->disconnect();
        }

        // read from the most recent, handled from the oldest, like the mailbox
        return array_reverse($messages);
    }

    public function fetchBody(User $user, IncomingMessage $message): string
    {
        $this->refuseDemo($user);
        if ($message->uid === null) {
            throw new \RuntimeException('message sans identifiant IMAP');
        }
        if ($message->messageId === '') {
            // without a Message-ID, nothing proves that the UID still points to this reply
            throw new \RuntimeException('message sans Message-ID');
        }

        $client = $this->imap($user->email, (string) $user->gmail_app_password);
        try {
            $inbox = $client->getFolderByPath('INBOX') ?? throw new \RuntimeException('boîte de réception introuvable');
            $found = $inbox->query()->setSequence(IMAP::ST_UID)->leaveUnread()->setFetchBody(false)->getMessageByUid($message->uid);
            // never the text of another email: the UID must still point to the reply that was read
            $messageId = $this->headers($found)['message-id'] ?? '';
            if ((is_array($messageId) ? (string) reset($messageId) : (string) $messageId) !== $message->messageId) {
                throw new \RuntimeException('le message a changé dans la boîte');
            }
            if ((int) $found->get('size') > self::MAX_BODY_BYTES) {
                return '';
            }

            $found->parseBody();
            $text = trim($found->getTextBody()) !== '' ? $found->getTextBody() : ReplyText::fromHtml($found->getHTMLBody());

            return ReplyText::clean($text);
        } finally {
            $client->disconnect();
        }
    }

    public function saveDraft(User $user, string $to, string $subject, string $body, string $inReplyTo): void
    {
        $this->refuseDemo($user);
        $draft = (new Email)
            ->from(new Address($user->email, $user->name))
            ->to($to)
            ->subject($subject)
            ->text($body);
        $draft->getHeaders()->addIdHeader('In-Reply-To', trim($inReplyTo, '<>'));
        $draft->getHeaders()->addIdHeader('References', trim($inReplyTo, '<>'));

        $client = $this->imap($user->email, (string) $user->gmail_app_password);
        try {
            $folder = collect($client->getFolders(false))->first(fn ($f): bool => (bool) preg_match('/draft|brouillon/i', $f->path));
            if ($folder === null) {
                throw new \RuntimeException('dossier Brouillons introuvable');
            }
            $folder->appendMessage($draft->toString(), ['\\Draft'], Carbon::now());
        } finally {
            $client->disconnect();
        }
    }

    public function canConnect(string $email, string $appPassword): bool
    {
        try {
            $transport = $this->smtpTransport($email, $appPassword);
            $transport->start();
            $transport->stop();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The email as it leaves. A follow-up carries In-Reply-To and References (the Message-ID of our first email):
     * without them, the company's mail client shows a second, unrelated email instead of the same thread.
     */
    protected function message(User $user, string $to, string $subject, string $body, string $messageId, ?string $inReplyTo): Email
    {
        $email = (new Email)
            ->from(new Address($user->email, $user->name))
            ->to($to)
            ->subject($subject)
            ->text($body);
        $email->getHeaders()->addIdHeader('Message-ID', trim($messageId, '<>'));
        if ($inReplyTo !== null && $inReplyTo !== '') {
            $email->getHeaders()->addIdHeader('In-Reply-To', trim($inReplyTo, '<>'));
            $email->getHeaders()->addIdHeader('References', trim($inReplyTo, '<>'));
        }

        return $email;
    }

    /** Last lock: even if everything else failed, the demo account never reaches Gmail. */
    private function refuseDemo(User $user): void
    {
        if ($user->is_demo) {
            throw new \LogicException('Compte de démonstration : Gmail est désactivé.');
        }
    }

    private function mailer(string $email, string $appPassword): Mailer
    {
        return new Mailer($this->smtpTransport($email, $appPassword));
    }

    /**
     * SMTP over TLS from the first byte (port 465). The certificate of smtp.gmail.com is checked (PHP's default,
     * never turned off here): without it, anybody on the way could read the app password.
     */
    protected function smtpTransport(string $email, string $appPassword): EsmtpTransport
    {
        $transport = new EsmtpTransport('smtp.gmail.com', 465, true);
        $transport->setUsername($email);
        $transport->setPassword(str_replace(' ', '', $appPassword));

        return $transport;
    }

    /** Replaced by a fake client in tests. */
    protected function imap(string $email, string $appPassword): Client
    {
        return $this->imapClient($email, $appPassword)->connect();
    }

    /** IMAP over TLS (port 993), certificate checked ("validate_cert"), for the same reason as SMTP. */
    protected function imapClient(string $email, string $appPassword): Client
    {
        return (new ClientManager)->make([
            'host' => 'imap.gmail.com',
            'port' => 993,
            'encryption' => 'ssl',
            'validate_cert' => true,
            'username' => $email,
            'password' => str_replace(' ', '', $appPassword),
            'protocol' => 'imap',
        ]);
    }

    /**
     * Decoded headers, names in lower case (« Message-Id », « In-reply-to », « REFERENCES » are all valid).
     *
     * @return array<string, string|list<string>>
     */
    private function headers(Message $message): array
    {
        return array_change_key_case(iconv_mime_decode_headers((string) $message->getHeader()?->raw, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: [], CASE_LOWER);
    }

    private function toIncoming(Message $message): IncomingMessage
    {
        $headers = $this->headers($message);
        $first = fn ($value) => is_array($value) ? (string) reset($value) : (string) $value;

        $from = $first($headers['from'] ?? '');
        preg_match(self::EMAIL, $from, $fromEmail);
        preg_match(self::EMAIL, $first($headers['reply-to'] ?? ''), $replyTo);
        preg_match_all('/<[^>]+>/', $first($headers['in-reply-to'] ?? '').' '.$first($headers['references'] ?? ''), $refs);

        $subject = $first($headers['subject'] ?? '');
        try {
            // the sender's offset is turned into the site's time zone: the date is stored without its offset
            $date = Carbon::parse($first($headers['date'] ?? 'now'))->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            $date = Carbon::now();
        }

        $incoming = new IncomingMessage(
            from: strtolower($fromEmail[0] ?? $from),
            subject: $subject,
            date: $date,
            messageId: $first($headers['message-id'] ?? ''),
            references: $refs[0],
            automatic: IncomingMessage::looksAutomatic($subject, $headers),
            failedRecipients: [],
            replyTo: strtolower($replyTo[0] ?? ''),
            uid: $message->getSequenceId(),
        );
        if (! empty($headers['x-failed-recipients'])) {
            preg_match_all(self::EMAIL, $first($headers['x-failed-recipients']), $f);
            $incoming->failedRecipients = array_map('strtolower', $f[0]);
        } elseif ($incoming->isBounce()) {
            // the refused address is only written in the body of this delivery error
            preg_match_all(self::EMAIL, mb_substr($this->bounceText($message), 0, 5000), $f);
            $incoming->failedRecipients = array_values(array_unique(array_map('strtolower', $f[0])));
        }

        return $incoming;
    }

    /** Text of a delivery error, downloaded only now and only if it is small enough ('' otherwise). */
    private function bounceText(Message $message): string
    {
        try {
            if ((int) $message->get('size') > self::MAX_BOUNCE_BYTES) {
                return '';
            }

            return $message->parseBody()->getTextBody();
        } catch (\Throwable) {
            return '';
        }
    }
}
