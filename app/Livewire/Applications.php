<?php

namespace App\Livewire;

use App\Enums\ApplicationStatus;
use App\Enums\ReplyCategory;
use App\Enums\ReplyType;
use App\Models\JobApplication;
use App\Models\Reply;
use App\Services\ApplicationStatusChanger;
use App\Services\ReplyCorrector;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Follow-up table (replaces the Excel sheet of the prototype).
 */
#[Title('Candidatures')]
class Applications extends Component
{
    use WithPagination;

    #[Url]
    public string $status = '';

    #[Url]
    public string $search = '';

    public ?int $selectedId = null;

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /** @return LengthAwarePaginator<int, JobApplication> */
    #[Computed]
    public function applications()
    {
        $statuses = match ($this->status) {
            'sent' => ApplicationStatus::awaitingReply(),
            'interview' => [ApplicationStatus::Interview, ApplicationStatus::Positive],
            '' => [],
            default => array_filter([ApplicationStatus::tryFrom($this->status)]),
        };

        return Auth::user()->jobApplications()
            ->with('company')
            ->when($statuses, fn ($q) => $q->withStatus(...$statuses))
            // same limit as the API (100 characters): the text comes from the URL and goes into two LIKE
            ->when($this->search, fn ($q) => $q->companyMatching(mb_substr($this->search, 0, 100)))
            ->orderByRaw('sent_at is null')
            ->orderByDesc('sent_at')
            ->orderBy('priority')
            ->orderBy('distance_km')
            ->paginate(25);
    }

    #[Computed]
    public function selected(): ?JobApplication
    {
        return $this->selectedId
            ? Auth::user()->jobApplications()->with(['company', 'replies', 'sentEmails'])->find($this->selectedId)
            : null;
    }

    public function show(int $id): void
    {
        $this->selectedId = $id;
        $this->modal('details')->show();
    }

    public function setStatus(int $id, string $status, ApplicationStatusChanger $changer): void
    {
        validator(['value' => $status], ['value' => ['required', Rule::in(array_map(fn ($s) => $s->value, ApplicationStatus::manualChoices()))]])->validate();

        $application = Auth::user()->jobApplications()->with('company')->findOrFail($id);
        $changer->change($application, ApplicationStatus::from($status));

        Flux::toast(text: $application->company->name.' : '.$application->status->label());
    }

    /**
     * The student corrects the category the model gave a reply (or gives one when there is none).
     * Only a reply to one of their own applications, never a delivery error (404 otherwise).
     */
    public function correctReply(int $replyId, string $category, ReplyCorrector $corrector): void
    {
        validator(['category' => $category], ['category' => ['required', Rule::enum(ReplyCategory::class)]])->validate();

        $reply = Reply::query()
            ->whereIn('job_application_id', Auth::user()->jobApplications()->select('id'))
            ->where('type', '!=', ReplyType::Bounce->value)
            ->findOrFail($replyId);
        $chosen = ReplyCategory::from($category);
        $corrector->correct(Auth::user(), $reply, $chosen);
        unset($this->selected);

        Flux::toast(text: 'Réponse classée : '.$chosen->label());
    }
}
