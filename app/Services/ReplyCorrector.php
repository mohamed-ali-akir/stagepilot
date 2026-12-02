<?php

namespace App\Services;

use App\Enums\ReplyCategory;
use App\Enums\ReplyType;
use App\Models\ActivityLog;
use App\Models\Reply;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The student corrects the category of a reply. The correction wins over the prediction on screen, is never
 * overwritten by a new prediction, and is exported to retrain the model (ml:export-replies).
 * Only the category changes: the application status stays the student's own choice.
 */
class ReplyCorrector
{
    public function correct(User $user, Reply $reply, ReplyCategory $category): void
    {
        // checked here too, not only by the screen: any future caller (API...) gets the same rule
        $reply->loadMissing('jobApplication');
        if ($reply->jobApplication->user_id !== $user->id) {
            throw new AuthorizationException('Cette réponse ne fait pas partie de tes candidatures.');
        }
        if ($reply->type === ReplyType::Bounce) {
            throw new \InvalidArgumentException('Une adresse invalide ne se classe pas.');
        }

        $reply->update(['corrected_label' => $category, 'corrected_at' => now()]);

        $reply->loadMissing('jobApplication');
        $before = $reply->predicted_label ? ' (proposée : '.$reply->predicted_label->label().')' : '';
        ActivityLog::record($user, 'reply_corrected', $category->label().$before.' : '.mb_substr((string) $reply->subject, 0, 80), $reply->jobApplication);
    }
}
