<?php

namespace App\Livewire;

use App\Enums\ApplicationStatus;
use App\Models\ActivityLog;
use App\Models\JobApplication;
use App\Services\Hooks\HookRules;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Hooks waiting for the student: approve, edit or discard each one.
 */
#[Title('À valider')]
class Review extends Component
{
    /**
     * Hooks being edited, by application id.
     *
     * @var array<int, string>
     */
    public array $drafts = [];

    /** @return Collection<int, JobApplication> */
    #[Computed]
    public function applications()
    {
        return Auth::user()->jobApplications()
            ->withStatus(ApplicationStatus::PendingReview)
            ->where(fn ($q) => $q->whereNotNull('hook')->orWhereNotNull('hook_error'))
            ->with('company')
            ->orderByRaw('hook is null')
            ->orderBy('priority')
            ->orderBy('distance_km')
            ->limit(30)
            ->get();
    }

    #[Computed]
    public function waitingPreparation(): int
    {
        return Auth::user()->jobApplications()->withStatus(ApplicationStatus::PendingReview)->whereNull('hook')->whereNull('hook_error')->count();
    }

    public function edit(int $id): void
    {
        $this->drafts[$id] = (string) $this->find($id)->hook;
    }

    public function approve(int $id, HookRules $rules): void
    {
        $application = $this->find($id);
        $hook = trim($this->drafts[$id] ?? (string) $application->hook);

        if ($problems = $rules->problems($hook, $application->company->name)) {
            $this->addError("drafts.$id", 'À corriger : '.implode(', ', $problems).'.');

            return;
        }
        // blocked for every student (« do not contact » chosen by two students) after the hook was written: never sent
        if ($application->company->blocked) {
            $this->addError("drafts.$id", 'Cette entreprise ne doit plus être contactée : écarte cette candidature.');

            return;
        }
        if (! $application->company->email) {
            $this->addError("drafts.$id", 'Pas d\'email pour cette entreprise.');

            return;
        }

        $edited = $hook !== (string) $application->hook;
        $application->update([
            'hook' => $hook,
            'status' => ApplicationStatus::Ready,
            'approved_at' => now(),
            'hook_error' => null,
            // a hook rewritten by the student no longer relies on the AI's proof
            'hook_generated' => $application->hook_generated && ! $edited,
        ]);
        unset($this->drafts[$id]);
        ActivityLog::record(Auth::user(), 'hook_approved', $hook, $application);
        Flux::toast(variant: 'success', text: $application->company->name.' : prête à partir.');
    }

    public function discard(int $id): void
    {
        $application = $this->find($id);
        $application->status = ApplicationStatus::Ignored;
        $application->addNote('écartée par toi');
        $application->save();
        unset($this->drafts[$id]);
        Flux::toast(text: $application->company->name.' écartée.');
    }

    /**
     * Only an application still waiting for review: a stale page (or a forged call) must not bring a sent,
     * answered or refused application back to « ready » or « discarded ».
     */
    private function find(int $id): JobApplication
    {
        return Auth::user()->jobApplications()->withStatus(ApplicationStatus::PendingReview)->with('company')->findOrFail($id);
    }
}
