<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\ValidationMode;
use App\Models\ActivityLog;
use App\Models\JobApplication;
use App\Models\User;
use App\Services\Hooks\HookGenerator;
use App\Services\Hooks\HookProposal;
use App\Services\Hooks\HookVerifier;
use App\Services\Hooks\SiteText;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Prepares the next applications of a student: finds the website and the email of each company,
 * asks Claude for a hook, and only keeps hooks whose proof is found on the company's site.
 * Never sends anything.
 */
class ApplicationPreparer
{
    /**
     * Every hook waits for the student, whatever the engine:
     *  - an AI (Claude, Mistral, Groq, local AI) reads the company's site, and anybody can write on a site
     *    a sentence meant to steer the AI (prompt injection): a human reads the hook before it is sent;
     *  - the template engine (no AI) is less reliable.
     * Also used by the questionnaire, which greys out the automatic mode.
     */
    public static function allowsAutomaticValidation(HookGenerator $generator): bool
    {
        return false;
    }

    public function __construct(
        private CompanySearch $search,
        private WebsiteFinder $websites,
        private EmailFinder $emails,
        private SiteText $siteText,
        private HookGenerator $generator,
        private HookVerifier $verifier,
    ) {}

    /**
     * Hooks the student can still have written today: `prepare_daily_limit` hooks a day, and never more than
     * `prepare_daily_call_limit` calls to the hook engine, refused or off-topic hooks included. The AI key is
     * shared by every student of the site: one student cannot use up its free quota for the others.
     */
    public static function remainingToday(User $user): int
    {
        $today = ActivityLog::where('user_id', $user->id)->where('created_at', '>=', today());
        $written = (clone $today)->where('action', 'hook_written')->count();
        $requested = (clone $today)->where('action', 'hook_requested')->count();

        return max(0, min(
            config()->integer('stagepilot.prepare_daily_limit') - $written,
            config()->integer('stagepilot.prepare_daily_call_limit') - $requested,
        ));
    }

    /** Why nothing more is prepared today, for the journal and the dashboard. */
    public static function dailyLimitReached(): string
    {
        return 'limite du jour atteinte : '.config('stagepilot.prepare_daily_limit').' accroches ou '
            .config('stagepilot.prepare_daily_call_limit').' essais';
    }

    /**
     * Prepares companies one by one until $wanted hooks are written: a discarded company (no website, no email...)
     * does not count, the next one is tried. Stops at the daily limit, after `prepare_max_companies` companies,
     * or when the search finds nothing new.
     *
     * @return array{searched: int, prepared: int, ignored: int, failed: int}
     */
    public function prepare(User $user, ?int $wanted = null): array
    {
        $wanted = min($wanted ?? config('stagepilot.prepare_batch_size'), self::remainingToday($user));
        $stats = ['searched' => 0, 'prepared' => 0, 'ignored' => 0, 'failed' => 0];
        $tried = 0;
        $searched = false;

        while ($stats['prepared'] < $wanted && $tried < config('stagepilot.prepare_max_companies') && self::remainingToday($user) > 0) {
            $application = $this->candidates($user)->first();
            if (! $application) {
                // no company left to try: one new search, then stop if it finds nothing new
                if ($searched || ! ($stats['searched'] = $this->searchFor($user))) {
                    break;
                }
                $searched = true;

                continue;
            }
            $tried++;
            try {
                // each outcome takes the application out of the candidates (hook, hook_error or ignored)
                $stats[$this->prepareOne($user, $application)]++;
            } catch (\Throwable $e) {
                // one company that breaks (odd site, API down, unexpected data) must not stop the others:
                // the error goes to the log, the company is set aside for the student to handle by hand
                report($e);
                $application->update(['hook_error' => 'erreur pendant la préparation : à reprendre à la main']);
                $stats['failed']++;
            }
        }

        $limit = self::remainingToday($user) === 0 ? ' ('.self::dailyLimitReached().')' : '';
        ActivityLog::record($user, 'prepare', "{$stats['prepared']} accroche(s) prête(s), {$stats['ignored']} entreprise(s) écartée(s), {$stats['failed']} à reprendre à la main{$limit}");

        return $stats;
    }

    /** New companies found by the public search; a search that breaks counts as « nothing new », the day's journal is still written. */
    private function searchFor(User $user): int
    {
        try {
            return $this->search->searchFor($user);
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * Applications still to prepare: to review, no hook yet, no previous failure. Best first.
     *
     * @return HasMany<JobApplication, User>
     */
    private function candidates(User $user)
    {
        return $user->jobApplications()
            ->withStatus(ApplicationStatus::PendingReview)
            ->whereNull('hook')
            ->whereNull('hook_error')
            ->whereHas('company', fn ($q) => $q->where('blocked', false))
            ->orderBy('priority')
            ->orderBy('distance_km');
    }

    /**
     * @return 'prepared'|'ignored'|'failed'
     */
    public function prepareOne(User $user, JobApplication $application): string
    {
        $company = $application->company;

        if (! $company->website_searched) {
            if ($found = $this->websites->find($company)) {
                $company->website = $found['url'];
                $company->website_proof = $found['proof'];
            }
            $company->website_searched = true;
            $company->save();
        }
        if (! $company->website) {
            return $this->ignore($application, 'aucun site web trouvé');
        }

        if (! $company->email_searched) {
            $found = $this->emails->find($company->website, $company->name);
            $company->email = $found['email'];
            $company->phone ??= $found['phone'];
            $company->email_note = $found['notes'] ? implode(', ', $found['notes']) : null;
            $company->email_searched = true;
            $company->verified_at = now();
            $company->save();
        }
        if (! $company->email) {
            return $this->ignore($application, 'aucun email trouvé'.($company->phone ? ' : à appeler' : ''));
        }

        // counted before the call: a call that throws or whose hook is refused still used the engine's quota
        ActivityLog::record($user, 'hook_requested', null, $application);
        $proposal = $this->generator->propose($user, $company, $this->siteText->collect($company->website));
        if (! $proposal instanceof HookProposal) {
            $application->update(['hook_error' => mb_substr($proposal, 0, 250)]);

            return 'failed';
        }
        if (! $proposal->relevant) {
            // written by the AI from the site's text: bounded like hook_error (the notes are shown and kept)
            return $this->ignore($application, 'hors sujet : '.mb_substr($proposal->reason, 0, 200));
        }

        $problems = $this->verifier->check($company, $proposal->hook, $proposal->excerpt, $proposal->url);
        if ($problems) {
            $application->update(['hook_error' => mb_substr(implode(' ; ', $problems), 0, 250)]);
            ActivityLog::record($user, 'hook_rejected', implode(' ; ', $problems), $application);

            return 'failed';
        }

        $auto = $user->profile->validation_mode === ValidationMode::AutoWithVeto && self::allowsAutomaticValidation($this->generator);
        $application->fill([
            'hook' => $proposal->hook,
            'proof_excerpt' => $proposal->excerpt,
            'proof_url' => $proposal->url,
            'hook_generated' => true,
            'hook_error' => null,
            // auto mode: ready, but never sent the same day (one night to cancel)
            'status' => $auto ? ApplicationStatus::Ready : ApplicationStatus::PendingReview,
        ]);
        $application->save();
        ActivityLog::record($user, 'hook_written', $proposal->hook, $application);

        return 'prepared';
    }

    /** @return 'ignored' */
    private function ignore(JobApplication $application, string $reason): string
    {
        $application->status = ApplicationStatus::Ignored;
        $application->addNote($reason);
        $application->save();

        return 'ignored';
    }
}
