<?php

namespace App\Console\Commands;

use App\Enums\ReplyType;
use App\Models\JobApplication;
use App\Models\Reply;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('ml:export-replies {--output= : JSON Lines file to write (default: ml/data/raw/replies.jsonl)} {--user= : id of one student only}')]
#[Description('Exporte le texte des réponses (hors adresses invalides), avec leur prédiction et leur correction, en JSON Lines pour le module ML')]
class ExportReplies extends Command
{
    public function handle(): int
    {
        $userId = $this->option('user');
        if ($userId !== null) {
            $userId = filter_var($userId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($userId === false || ! User::whereKey($userId)->exists()) {
                $this->error('Aucun étudiant avec cet id.');

                return self::FAILURE;
            }
        }

        $output = $this->option('output');
        $path = is_string($output) && $output !== '' ? $output : base_path('ml/data/raw/replies.jsonl');
        File::ensureDirectoryExists(dirname($path));

        // written next to the target, then renamed: a failed export never leaves half a file behind;
        // the texts are personal data, readable by the owner only
        $temporary = $path.'.tmp';
        $file = fopen($temporary, 'wb');
        if ($file === false) {
            $this->error("Impossible d'écrire $path");

            return self::FAILURE;
        }
        chmod($temporary, 0600);

        $count = 0;
        try {
            $replies = Reply::query()
                ->whereIn('type', [ReplyType::Reply->value, ReplyType::AutoReply->value])
                ->whereNotNull('body')
                ->where('body', '!=', '') // too big, or entirely quoted: nothing to learn from
                ->when($userId, fn ($q, $id) => $q->whereIn('job_application_id', JobApplication::where('user_id', $id)->select('id')))
                ->with('jobApplication:id,status')
                ->lazyById(500);
            foreach ($replies as $reply) {
                $line = json_encode([
                    'id' => $reply->id,
                    'subject' => $reply->subject,
                    'body' => $reply->body,
                    'date' => $reply->received_at?->toIso8601String(),
                    'rule_type' => $reply->type->value,
                    // the status the student gave the application: a weak label
                    'application_status' => $reply->jobApplication->status->value,
                    // what the model said, and the student's correction: a strong label to retrain the model
                    'predicted_label' => $reply->predicted_label?->value,
                    'predicted_probability' => $reply->predicted_probability,
                    'model_version' => $reply->model_version,
                    'corrected_label' => $reply->corrected_label?->value,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
                if (fwrite($file, $line) !== strlen($line)) {
                    throw new \RuntimeException("écriture incomplète de $temporary (disque plein ?)");
                }
                $count++;
            }
            if (! fclose($file) || ! rename($temporary, $path)) {
                throw new \RuntimeException("impossible de remplacer $path");
            }
        } catch (\Throwable $e) {
            if (is_resource($file)) {
                fclose($file);
            }
            File::delete($temporary);
            $this->error('Export interrompu : '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("$count réponse(s) exportée(s) dans $path");

        return self::SUCCESS;
    }
}
