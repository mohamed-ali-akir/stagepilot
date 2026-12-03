<?php

namespace App\Console\Commands;

use App\Enums\ReplyType;
use App\Jobs\ClassifyReplyJob;
use App\Models\JobApplication;
use App\Models\Reply;
use App\Models\User;
use App\Services\Ml\HttpReplyClassifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ml:classify-replies {--user= : id of one student only} {--force : classify again the replies already classified (never the corrected ones)}')]
#[Description('Envoie au classement (file d\'attente) les réponses pas encore classées, pour classer l\'historique')]
class ClassifyReplies extends Command
{
    public function handle(): int
    {
        if (blank(config('services.ml.url'))) {
            $this->error('ML_SERVICE_URL est vide : aucun service de classement configuré.');

            return self::FAILURE;
        }
        if (! HttpReplyClassifier::acceptsUrl((string) config('services.ml.url'))) {
            $this->error('ML_SERVICE_URL refusée : https obligatoire (http seulement vers localhost).');

            return self::FAILURE;
        }

        $userId = $this->option('user');
        if ($userId !== null) {
            $userId = filter_var($userId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($userId === false || ! User::whereKey($userId)->exists()) {
                $this->error('Aucun étudiant avec cet id.');

                return self::FAILURE;
            }
        }

        $count = 0;
        Reply::query()
            ->whereIn('type', [ReplyType::Reply->value, ReplyType::AutoReply->value])
            ->whereNotNull('body')
            ->where('body', '!=', '')
            // the student's correction is the truth: never asked to the model again
            ->whereNull('corrected_label')
            ->unless($this->option('force'), fn ($q) => $q->whereNull('predicted_label'))
            ->when($userId, fn ($q, $id) => $q->whereIn('job_application_id', JobApplication::where('user_id', $id)->select('id')))
            ->select('id')
            ->lazyById(500)
            ->each(function (Reply $reply) use (&$count) {
                ClassifyReplyJob::dispatch($reply->id);
                $count++;
            });

        $this->info("$count réponse(s) envoyée(s) au classement (file d'attente).");

        return self::SUCCESS;
    }
}
