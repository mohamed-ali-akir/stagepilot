<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ApplicationSender;
use App\Services\DailyDigest;
use App\Services\ReplyChecker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('stagepilot:morning {--user= : id of one student only}')]
#[Description('Routine du matin : lit les réponses, programme les envois du jour, envoie le résumé')]
class MorningRoutine extends Command
{
    public function handle(ReplyChecker $replies, ApplicationSender $sender, DailyDigest $digest): int
    {
        // a student who found the internship is left alone: no reading of the mailbox, no daily summary in it
        $users = User::where('is_demo', false)
            ->whereHas('profile', fn ($q) => $q->whereNull('internship_found_at'))
            ->whereNotNull('gmail_app_password')
            ->when($this->option('user'), fn ($q, $id) => $q->whereKey($id))
            ->with('profile.program')
            ->get();

        foreach ($users as $user) {
            try {
                $found = $replies->check($user);
            } catch (\Throwable $e) {
                // safety first: if replies could not be read, nobody gets a follow-up today
                report($e);
                $this->error("{$user->name} : réponses illisibles ({$e->getMessage()}), aucun envoi");

                continue;
            }

            try {
                $blocked = $sender->blockedReason($user);
                $queued = $blocked ? 0 : $sender->scheduleToday($user);
            } catch (\Throwable $e) {
                // one student's problem (data, database) must not stop the morning of the students after him:
                // the error goes to the log, nothing is sent to him today, the next student is handled
                report($e);
                $this->error("{$user->name} : envois du jour non programmés ({$e->getMessage()})");

                continue;
            }
            $this->info("{$user->name} : {$found['replies']} réponse(s), $queued mail(s) programmé(s)".($blocked ? " ($blocked)" : ''));

            try {
                $digest->send($user, $found, $queued, $blocked);
            } catch (\Throwable $e) {
                $this->warn("Résumé non envoyé : {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
