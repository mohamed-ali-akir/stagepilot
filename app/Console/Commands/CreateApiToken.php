<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('stagepilot:api-token {email : the student\'s email} {--name=api : a name to recognise the token} {--days=30 : days before the token expires (1 to 365)} {--read-only : the token can read but not change a status}')]
#[Description('Crée un jeton d\'API personnel (Sanctum) pour un étudiant ; il n\'est affiché qu\'une fois')]
class CreateApiToken extends Command
{
    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        if (! $user || $user->is_demo) {
            $this->error('Aucun étudiant avec cet email (le compte démo n\'a pas de jeton).');

            return self::FAILURE;
        }

        // a token copied into a script or a tool can leak: it expires, and it only gets the rights it needs
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
        if ($days === false) {
            $this->error('--days doit être un nombre de jours entre 1 et 365.');

            return self::FAILURE;
        }
        $abilities = $this->option('read-only') ? ['read'] : ['read', 'write'];

        $name = $this->option('name');
        $expiresAt = now()->addDays($days);
        $token = $user->createToken(is_string($name) && $name !== '' ? $name : 'api', $abilities, $expiresAt)->plainTextToken;
        $this->line('Jeton (à garder secret, il ne sera plus affiché) :');
        $this->line($token);
        $this->line('Droits : '.implode(', ', $abilities).'. Expire le '.$expiresAt->format('d/m/Y').'.');

        return self::SUCCESS;
    }
}
