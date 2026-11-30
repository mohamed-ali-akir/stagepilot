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

    private const EMAIL = '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/';

    public function send(User $user, string $to, string $subject, string $body, ?string $attachmentPath, string $messageId): void
    {
        $this->refuseDemo($user);
        $email = (new Email)
            ->from(new Address($user->email, $user->name))
            ->to($to)
            ->subject($subject)
            ->text($body);
        $email->getHeaders()->addIdHeader('Message-ID', trim($messageId, '<>'));
        if ($attachmentPath && is_file($attachmentPath)) {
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
            // a delivery error that needs it (see toIncoming()). Without these limits, a full mailbox could fill
            // the memory of the worker.
            $found = $inbox->query()->whereSince($since->copy()->subDay())->leaveUnread()->setFetchBody(false)
                ->setFetchOrderDesc()->limit(self::MAX_MESSAGES)->get();
            foreach ($found as $message) {
                $messages[] = $this->toIncoming($message);
            }
        } finally {
            $client->disconnect();
        }

        // read from the most recent, handled from the oldest, like the mailbox
        return array_reverse($messages);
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
            $transport = new EsmtpTransport('smtp.gmail.com', 465, true);
            $transport->setUsername($email);
            $transport->setPassword($appPassword);
            $transport->start();
            $transport->stop();

            return true;
        } catch (\Throwable) {
            return false;
        }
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
        $transport = new EsmtpTransport('smtp.gmail.com', 465, true);
        $transport->setUsername($email);
        $transport->setPassword(str_replace(' ', '', $appPassword));

        return new Mailer($transport);
    }

    /** Replaced by a fake client in tests. */
    protected function imap(string $email, string $appPassword): Client
    {
        $client = (new ClientManager)->make([
            'host' => 'imap.gmail.com',
            'port' => 993,
            'encryption' => 'ssl',
            'validate_cert' => true,
            'username' => $email,
            'password' => str_replace(' ', '', $appPassword),
            'protocol' => 'imap',
        ]);

        return $client->connect();
    }

    private function toIncoming(Message $message): IncomingMessage
    {
        // header names are case-insensitive (« Message-Id », « In-reply-to », « REFERENCES » are all valid)
        $headers = array_change_key_case(iconv_mime_decode_headers($message->getHeader()->raw, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: [], CASE_LOWER);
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
