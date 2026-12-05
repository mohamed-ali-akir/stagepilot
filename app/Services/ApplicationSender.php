<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\SentEmailType;
use App\Jobs\SendApplicationJob;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\JobApplication;
use App\Models\SentEmail;
use App\Models\User;
use App\Services\Hooks\HookRules;
use App\Services\Mail\Mailbox;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends applications and follow-ups from the student's Gmail, with every safeguard of the prototype:
 * daily quota, no weekend / holiday, pause, stop once the internship is found, one email per company,
 * one follow-up only, hooks re-checked right before sending, one night to cancel automatic hooks.
 */
class ApplicationSender
{
    public function __construct(private Mailbox $mailbox, private EmailComposer $composer, private HookRules $rules) {}

    /** null = sending allowed today, otherwise the reason why not. */
    public function blockedReason(User $user): ?string
    {
        $profile = $user->profile;
        $today = now();

        return match (true) {
            $user->is_demo => 'compte de démonstration : aucun envoi',
            $profile === null => 'questionnaire pas terminé',
            $profile->internship_found_at !== null || $user->jobApplications()->withStatus(ApplicationStatus::InternshipSecured)->exists() => 'stage trouvé : plus aucun envoi',
            $profile->paused => 'envois en pause',
            ! $user->canSendEmails() => 'mot de passe d\'application Gmail manquant',
            $today->isWeekend() => 'pas d\'envoi le week-end',
            FrenchHolidays::includes($today) => 'jour férié',
            $today->greaterThan($profile->lastSendingDay()) => 'trop près du début du stage',
            default => null,
        };
    }

    public function remainingQuota(User $user): int
    {
        $quota = min((int) $user->profile->daily_quota, (int) config('stagepilot.max_daily_quota'));
        $sentToday = SentEmail::whereIn('job_application_id', $user->jobApplications()->select('id'))
            ->where('sent_at', '>=', now()->startOfDay())
            ->count();

        return max(0, $quota - $sentToday);
    }

    /**
     * What should be sent now: follow-ups first, then ready applications (priority A first).
     *
     * @return Collection<int, array{type: SentEmailType, application: JobApplication}>
     */
    public function dueTasks(User $user): Collection
    {
        $followUps = $user->jobApplications()
            ->with('company')
            ->withStatus(ApplicationStatus::Sent)
            ->where('sent_at', '<=', now()->subDays(config('stagepilot.follow_up_after_days')))
            ->whereDoesntHave('sentEmails', fn ($q) => $q->where('type', SentEmailType::FollowUp->value))
            ->orderBy('sent_at')
            ->get()
            ->map(fn ($a) => ['type' => SentEmailType::FollowUp, 'application' => $a]);

        $applications = $user->jobApplications()
            // the monthly count of each company comes with the list (one query, not one per application)
            ->with(['company' => fn ($q) => $q->withCount(['jobApplications as sent_this_month_count' => fn ($q) => $q->where('sent_at', '>=', now()->subMonth())])])
            ->withStatus(ApplicationStatus::Ready)
            ->orderBy('priority')
            ->orderBy('distance_km')
            ->get()
            ->filter(fn ($a) => $this->canSendApplication($a) === null)
            ->map(fn ($a) => ['type' => SentEmailType::Application, 'application' => $a]);

        return $followUps->concat($applications)->filter(fn ($t) => ! $t['application']->company->blocked)->values();
    }

    /** null = this application can be sent, otherwise why not. */
    public function canSendApplication(JobApplication $application): ?string
    {
        $company = $application->company;

        return match (true) {
            blank($company->email) => 'pas d\'email',
            $company->blocked => 'entreprise bloquée',
            ! $this->rules->isValid($application->hook, $company->name) => 'accroche hors règles : '.implode(', ', $this->rules->problems($application->hook, $company->name)),
            // automatic hook (no manual approval): never sent the day it was written
            $application->approved_at === null && $application->updated_at->isToday() => 'accroche écrite aujourd\'hui : envoi demain',
            ($company->sent_this_month_count ?? $company->applicationsSentThisMonth()) >= Company::MONTHLY_APPLICATION_LIMIT => 'déjà 2 candidatures ce mois-ci pour cette entreprise',
            default => null,
        };
    }

    /**
     * Queues today's emails, spaced out by a random pause (1 to 3 minutes).
     *
     * @return int number of emails queued
     */
    public function scheduleToday(User $user): int
    {
        if ($reason = $this->blockedReason($user)) {
            ActivityLog::record($user, 'sending_skipped', $reason);

            return 0;
        }

        $tasks = $this->dueTasks($user)->take($this->remainingQuota($user));
        [$min, $max] = config('stagepilot.pause_between_emails');
        $delay = 0;
        $queued = 0;
        foreach ($tasks as $task) {
            $job = (new SendApplicationJob($task['application']->id, $task['type']))->delay(now()->addSeconds($delay));
            if ($this->queueOnce($job)) {
                $queued++;
                $delay += random_int($min, $max);
            }
        }

        return $queued;
    }

    /**
     * Queues the job unless the same email already waits in the queue (ShouldBeUnique). dispatch() skips such
     * a job without telling: its uniqueness lock is taken here, as dispatch() would, to know whether it was queued.
     */
    private function queueOnce(SendApplicationJob $job): bool
    {
        $lock = new UniqueLock(app(CacheRepository::class));
        if (! $lock->acquire($job)) {
            return false;
        }
        try {
            Bus::dispatch($job);
        } catch (Throwable $e) {
            $lock->release($job);

            throw $e;
        }

        return true;
    }

    /**
     * Sends one email now, after checking everything again (the job may run minutes later).
     *
     * @return string|null error, or null if sent
     */
    public function send(JobApplication $application, SentEmailType $type): ?string
    {
        // two workers (or a job and a manual run) on the same application: only one checks and sends at a time
        $lock = Cache::lock('send-application:'.$application->id, 120);
        if (! $lock->get()) {
            return 'envoi déjà en cours';
        }
        try {
            // read again under the lock: the other sender may have just sent it
            return $this->sendLocked($application->refresh(), $type);
        } finally {
            $lock->release();
        }
    }

    private function sendLocked(JobApplication $application, SentEmailType $type): ?string
    {
        $user = $application->user;
        $application->loadMissing('company');

        if ($reason = $this->blockedReason($user)) {
            return $reason;
        }
        if ($this->remainingQuota($user) <= 0) {
            return 'quota du jour atteint';
        }
        if ($application->sentEmails()->where('type', $type->value)->exists()) {
            return 'déjà envoyé';
        }
        if ($type === SentEmailType::Application) {
            if ($application->status !== ApplicationStatus::Ready) {
                return 'candidature plus prête ('.$application->status->label().')';
            }
            if ($reason = $this->canSendApplication($application)) {
                return $reason;
            }
            $email = $this->composer->application($user, $application);
        } else {
            if ($application->status !== ApplicationStatus::Sent) {
                return 'relance inutile ('.$application->status->label().')';
            }
            // the company may have been set to « do not contact » after the follow-up was queued
            if ($application->company->blocked) {
                return 'entreprise bloquée';
            }
            $email = $this->composer->followUp($user, $application);
        }

        $messageId = '<'.Str::uuid().'@'.Str::after($user->email, '@').'>';
        $cv = $user->profile->cv_path ? Storage::disk('local')->path($user->profile->cv_path) : null;
        if ($cv !== null && ! is_file($cv)) {
            // never an application without its CV: the student sends it again in the questionnaire
            ActivityLog::record($user, 'send_failed', 'CV introuvable', $application);

            return 'CV introuvable : renvoie-le dans le questionnaire';
        }
        // a follow-up « Re: » answers our first email: same thread in the company's mailbox
        $inReplyTo = $type === SentEmailType::FollowUp
            ? $application->sentEmails()->where('type', SentEmailType::Application->value)->value('message_id')
            : null;

        try {
            $this->mailbox->send($user, $application->company->email, $email['subject'], $email['body'], $cv, $messageId, $inReplyTo);
        } catch (Throwable $e) {
            $application->addNote('envoi refusé : '.mb_substr($e->getMessage(), 0, 120));
            $application->save();
            ActivityLog::record($user, 'send_failed', $e->getMessage(), $application);

            return 'erreur Gmail : '.$e->getMessage();
        }

        DB::transaction(function () use ($application, $type, $messageId) {
            $application->sentEmails()->create([
                'type' => $type,
                'recipient' => $application->company->email,
                'message_id' => $messageId,
                'sent_at' => now(),
            ]);
            if ($type === SentEmailType::Application) {
                $application->update(['status' => ApplicationStatus::Sent, 'sent_at' => now()]);
            } else {
                $application->update(['status' => ApplicationStatus::FollowedUp, 'followed_up_at' => now()]);
            }
        });
        ActivityLog::record($user, $type === SentEmailType::Application ? 'application_sent' : 'follow_up_sent', $application->company->email, $application);

        return null;
    }
}
