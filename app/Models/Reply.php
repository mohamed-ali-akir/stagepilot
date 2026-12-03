<?php

namespace App\Models;

use App\Enums\ReplyCategory;
use App\Enums\ReplyType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property ReplyType $type
 * @property string|null $subject
 * @property string|null $body text of the reply, quoted part removed (null: never downloaded)
 * @property CarbonImmutable|null $received_at
 * @property bool $draft_created
 * @property ReplyCategory|null $predicted_label category predicted by the ML service (an aid, never a decision)
 * @property float|null $predicted_probability probability of the predicted category, between 0 and 1
 * @property string|null $model_version version of the model that made the prediction
 * @property CarbonImmutable|null $predicted_at
 * @property ReplyCategory|null $corrected_label category chosen by the student (kept to retrain the model)
 * @property CarbonImmutable|null $corrected_at
 */
#[Fillable(['job_application_id', 'type', 'sender', 'subject', 'body', 'message_id', 'received_at', 'draft_created',
    'predicted_label', 'predicted_probability', 'model_version', 'predicted_at', 'corrected_label', 'corrected_at'])]
class Reply extends Model
{
    protected function casts(): array
    {
        return [
            'type' => ReplyType::class,
            'received_at' => 'datetime',
            'draft_created' => 'boolean',
            'predicted_label' => ReplyCategory::class,
            'predicted_probability' => 'float',
            'predicted_at' => 'datetime',
            'corrected_label' => ReplyCategory::class,
            'corrected_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<JobApplication, $this> */
    public function jobApplication(): BelongsTo
    {
        return $this->belongsTo(JobApplication::class);
    }

    /** The category shown to the student: their correction first, else the prediction. */
    public function category(): ?ReplyCategory
    {
        return $this->corrected_label ?? $this->predicted_label;
    }

    /** The model hesitated (probability under the threshold) and the student has not checked yet. */
    public function needsReview(): bool
    {
        return $this->predicted_label !== null
            && $this->corrected_label === null
            && $this->predicted_probability !== null
            && $this->predicted_probability < (float) config('services.ml.review_threshold');
    }

    /** A delivery error is never classified; real and automatic replies are, once their text is known. */
    public function isClassifiable(): bool
    {
        return $this->type !== ReplyType::Bounce && $this->body !== null && $this->body !== '';
    }

    /** Text sent to the model: subject, line break, body (as in training, ml/stagepilot_ml). */
    public function classificationText(): string
    {
        return ($this->subject ?? '')."\n".($this->body ?? '');
    }
}
