<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\ReplyType;
use App\Jobs\ClassifyReplyJob;
use App\Models\ActivityLog;
use App\Models\JobApplication;
use App\Models\Reply;
use App\Models\SentEmail;
use App\Models\User;
use App\Services\Mail\IncomingMessage;
use App\Services\Mail\Mailbox;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Reads the student's inbox (read-only) and recognises, for each application waiting for an answer:
 * - a real reply      -> status "reply_received" + a reply draft saved in Gmail
 * - an automatic one  -> only a note (out of office...), the follow-up still happens
 * - a delivery error  -> status "do_not_contact" (the address does not exist)
 * Statuses the student set by hand are never changed.
 * The text of a (real or automatic) reply is kept, quoted part removed; other emails are never downloaded.
 * That text is then sent to the ML service by a queued job (ClassifyReplyJob), which only adds a badge.
 */
class ReplyChecker
{
    public function __construct(private Mailbox $mailbox, private EmailComposer $composer) {}

    /**
     * @return array{replies: int, automatic: int, bounces: int}
     */
    public function check(User $user): array
    {
        $stats = ['replies' => 0, 'automatic' => 0, 'bounces' => 0];
        $waiting = $user->jobApplications()
            ->with('company')
            ->withStatus(...ApplicationStatus::awaitingReply())
            ->get();
        if ($waiting->isEmpty()) {
            return $stats;
        }

        $since = $waiting->min('sent_at') ?? now()->subMonth();
        $byEmail = $waiting->keyBy(fn ($a) => strtolower((string) $a->company->email));
        $byMessageId = SentEmail::whereIn('job_application_id', $waiting->pluck('id'))->pluck('job_application_id', 'message_id');
        $known = Reply::whereIn('job_application_id', $user->jobApplications()->select('id'))->pluck('message_id')->filter()->flip();

        foreach ($this->mailbox->messagesSince($user, $since) as $message) {
            $messageId = self::storedId($message);
            if ($messageId !== null && isset($known[$messageId])) {
                continue;
            }
            if (str_contains($message->from, strtolower($user->email))) {
                continue;
            }

            if ($message->isBounce()) {
                foreach (array_intersect($message->failedRecipients, $byEmail->keys()->all()) as $address) {
                    if ($this->bounce($user, $byEmail[$address], $message)) {
                        $stats['bounces']++;
                    }
                }

                continue;
            }

            $application = $this->match($message, $byMessageId, $byEmail, $waiting);
            if (! $application || ! in_array($application->status, ApplicationStatus::awaitingReply(), true)) {
                continue;
            }
            if ($message->date->lt($application->sent_at->startOfDay())) {
                continue;
            }
            if ($messageId === null && $this->alreadyRecorded($application, $message)) {
                continue;
            }

            if ($message->automatic) {
                $reply = $this->record($application, $message, ReplyType::AutoReply);
                $application->addNote('réponse automatique : '.mb_substr($message->subject, 0, 80));
                $application->save();
                $this->storeBody($user, $message, $reply);
                $this->classify($reply);
                $stats['automatic']++;

                continue;
            }

            $reply = $this->record($application, $message, ReplyType::Reply);
            $application->status = ApplicationStatus::ReplyReceived;
            $application->addNote('réponse de '.$message->from.' : '.mb_substr($message->subject, 0, 80));
            $application->save();
            // the subject is written by the sender: bounded like the stored reply (record())
            ActivityLog::record($user, 'reply_received', mb_substr($message->from, 0, 250).' : '.mb_substr($message->subject, 0, 250), $application);
            $this->storeBody($user, $message, $reply);
            $this->classify($reply);
            $this->saveDraft($user, $message, $reply);
            $stats['replies']++;
        }

        return $stats;
    }

    /** Linked by the Message-ID of our email (works even if they answer from another address), else by domain. */
    /**
     * @param  Collection<string, int>  $byMessageId  Message-ID of our emails => application id
     * @param  EloquentCollection<string, JobApplication>  $byEmail  company email => application
     * @param  EloquentCollection<int, JobApplication>  $waiting  the applications read at the start of the check
     */
    private function match(IncomingMessage $message, Collection $byMessageId, EloquentCollection $byEmail, EloquentCollection $waiting): ?JobApplication
    {
        foreach ($message->references as $reference) {
            if (isset($byMessageId[$reference])) {
                // the same object as in $byEmail, never a second copy: a status changed by a first message must be
                // seen by the next one (a second reply, or a bounce, of the same company in the same check)
                return $waiting->firstWhere('id', $byMessageId[$reference]);
            }
        }

        $domain = substr(strrchr($message->from, '@') ?: '', 1);
        foreach ($byEmail as $email => $application) {
            $companyDomain = substr(strrchr($email, '@') ?: '', 1);
            // the same list as the one that let the company's address be kept (EmailFinder): a company reached on
            // sfr.fr or icloud.com must not get every email from that provider as its reply
            $isProvider = in_array($companyDomain, EmailFinder::PROVIDERS, true);
            if ($message->from === $email || (! $isProvider && $domain !== '' && ($domain === $companyDomain || str_ends_with($domain, '.'.$companyDomain)))) {
                return $application;
            }
        }

        return null;
    }

    /** @return bool true if the delivery error was recorded (false: the application no longer waits for a reply) */
    private function bounce(User $user, JobApplication $application, IncomingMessage $message): bool
    {
        if (! in_array($application->status, ApplicationStatus::awaitingReply(), true)) {
            return false;
        }
        $this->record($application, $message, ReplyType::Bounce);
        $application->status = ApplicationStatus::DoNotContact;
        $application->addNote('adresse invalide (mail revenu en erreur)');
        $application->save();
        $application->company->refreshBlocked(); // an invalid address counts as a « ne pas contacter »
        ActivityLog::record($user, 'bounce', $application->company->email, $application);

        return true;
    }

    private function record(JobApplication $application, IncomingMessage $message, ReplyType $type): Reply
    {
        return $application->replies()->create([
            'type' => $type,
            'sender' => mb_substr($message->from, 0, 250),
            'subject' => mb_substr($message->subject, 0, 250),
            'message_id' => self::storedId($message),
            'received_at' => $message->date,
        ]);
    }

    /**
     * An email without Message-ID cannot be recognised by it: an automatic reply (the application keeps waiting)
     * would be recorded again every morning. It is recognised by its sender, subject and date, as stored.
     */
    private function alreadyRecorded(JobApplication $application, IncomingMessage $message): bool
    {
        return $application->replies()
            ->whereNull('message_id')
            ->where('sender', mb_substr($message->from, 0, 250))
            ->where('subject', mb_substr($message->subject, 0, 250))
            ->where('received_at', $message->date)
            ->exists();
    }

    /**
     * The Message-ID as stored: the column holds 255 characters, and a Message-ID is written by the sender.
     * The same cut is used to recognise the message at the next check.
     */
    private static function storedId(IncomingMessage $message): ?string
    {
        return $message->messageId !== '' ? mb_substr($message->messageId, 0, 250) : null;
    }

    /**
     * Keeps the text of a reply linked to an application (to classify replies). Downloaded once, when the reply
     * is recorded; if Gmail fails, the reply stays recorded without its text (body null).
     */
    private function storeBody(User $user, IncomingMessage $message, Reply $reply): void
    {
        try {
            $reply->update(['body' => $this->mailbox->fetchBody($user, $message)]);
        } catch (\Throwable $e) {
            ActivityLog::record($user, 'body_failed', $e->getMessage(), $reply->jobApplication);
        }
    }

    /**
     * Queues the classification of the text. Never blocks the check: with the "sync" queue the job runs here
     * and may fail (its failed() already logs it), and pushing to the queue itself may fail.
     */
    private function classify(Reply $reply): void
    {
        if (! $reply->isClassifiable()) {
            return;
        }
        try {
            ClassifyReplyJob::dispatch($reply->id);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function saveDraft(User $user, IncomingMessage $message, Reply $reply): void
    {
        $subject = preg_match('/^re\s?:/i', $message->subject) ? $message->subject : 'Re: '.$message->subject;
        try {
            $this->mailbox->saveDraft($user, $message->replyTo ?: $message->from, $subject, $this->composer->replyDraft($user), $message->messageId);
            $reply->update(['draft_created' => true]);
        } catch (\Throwable $e) {
            ActivityLog::record($user, 'draft_failed', $e->getMessage(), $reply->jobApplication);
        }
    }
}
