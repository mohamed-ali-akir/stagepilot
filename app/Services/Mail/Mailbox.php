<?php

namespace App\Services\Mail;

use App\Models\User;
use Carbon\CarbonInterface;

/**
 * The student's Gmail: send emails (SMTP), read replies (IMAP, read-only), save drafts.
 * Implemented by GmailMailbox; replaced by a fake in tests.
 */
interface Mailbox
{
    /**
     * @param  string  $messageId  "<...@gmail.com>", stored so replies can be linked back
     * @param  string|null  $inReplyTo  Message-ID of our first email, for a follow-up: the company sees one thread
     */
    public function send(User $user, string $to, string $subject, string $body, ?string $attachmentPath, string $messageId, ?string $inReplyTo = null): void;

    /**
     * @return list<IncomingMessage>
     */
    public function messagesSince(User $user, CarbonInterface $since): array;

    /**
     * Text of one reply linked to an application, quoted part removed and bounded (ReplyText::clean);
     * '' when the email is too big to be downloaded. Only called for a reply or an automatic reply that was
     * just recorded: never for the other emails of the mailbox, nor for delivery errors.
     */
    public function fetchBody(User $user, IncomingMessage $message): string;

    /** Saves a reply draft in Gmail > Drafts. It is NEVER sent. */
    public function saveDraft(User $user, string $to, string $subject, string $body, string $inReplyTo): void;

    /** Tries to log in (used to check the app password during onboarding). */
    public function canConnect(string $email, string $appPassword): bool;
}
