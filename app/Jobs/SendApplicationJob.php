<?php

namespace App\Jobs;

use App\Enums\SentEmailType;
use App\Models\JobApplication;
use App\Services\ApplicationSender;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one application or follow-up. Queued with a delay so emails are spaced out.
 * Unique while it waits in the queue: the same email queued twice (the morning routine run again) is queued once.
 */
class SendApplicationJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Seconds after which the uniqueness lock is released anyway (a worker that died with the job). */
    public int $uniqueFor = 86400;

    public function __construct(public int $applicationId, public SentEmailType $type) {}

    public function uniqueId(): string
    {
        return $this->applicationId.'-'.$this->type->value;
    }

    public function handle(ApplicationSender $sender): void
    {
        $application = JobApplication::find($this->applicationId);
        if ($application) {
            $sender->send($application, $this->type);
        }
    }
}
