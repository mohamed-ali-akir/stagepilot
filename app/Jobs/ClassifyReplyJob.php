<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Reply;
use App\Services\Ml\ReplyClassifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Asks the ML service for the category of one reply and stores the prediction (an aid shown as a badge, the
 * application status is never changed). Queued, after the transaction that recorded the reply: a slow or
 * broken service never delays nor breaks the reading of the inbox.
 */
class ClassifyReplyJob implements ShouldQueue
{
    use Queueable;

    /** The service may be waking up (free hosting): a few tries, further and further apart. */
    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public int $replyId)
    {
        $this->afterCommit();
    }

    /** @return list<int> seconds before the 2nd and the 3rd try */
    public function backoff(): array
    {
        return [30, 300];
    }

    public function handle(ReplyClassifier $classifier): void
    {
        $reply = Reply::find($this->replyId);
        // bounce, no text, or already corrected by the student: nothing to predict
        if ($reply === null || ! $reply->isClassifiable() || $reply->corrected_label !== null) {
            return;
        }

        $prediction = $classifier->classify($reply->classificationText());
        if ($prediction === null) {
            return; // no ML service configured
        }

        $reply->update([
            'predicted_label' => $prediction->category,
            'predicted_probability' => $prediction->probability,
            'model_version' => $prediction->modelVersion,
            'predicted_at' => now(),
        ]);
    }

    /** Last try failed: the student sees it in the activity log; nothing is thrown from here. */
    public function failed(?\Throwable $exception): void
    {
        try {
            $reply = Reply::with('jobApplication.user')->find($this->replyId);
            if ($reply !== null) {
                ActivityLog::record($reply->jobApplication->user, 'classification_failed',
                    mb_substr($exception?->getMessage() ?? 'erreur inconnue', 0, 250), $reply->jobApplication);
            }
        } catch (\Throwable $e) {
            Log::warning('classification_failed could not be logged', ['reply' => $this->replyId, 'error' => $e->getMessage()]);
        }
    }
}
