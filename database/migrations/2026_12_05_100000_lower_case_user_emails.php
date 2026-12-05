<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Addresses are now saved in lower case (registration and profile page). The ones saved before, as typed, are
 * put in lower case too, so that « Prenom.Nom@Ecole.fr » and « prenom.nom@ecole.fr » are one account everywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        $users = DB::table('users')->orderBy('id')->get(['id', 'email']);

        // two accounts that only differ by their capitals: which one to keep is the administrator's decision,
        // so nothing is changed until one of them has another address
        $duplicates = $users->groupBy(fn ($user) => Str::lower($user->email))->filter(fn ($same) => $same->count() > 1);
        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Mise en minuscules des adresses e-mail impossible, rien n\'a été modifié : ces adresses désignent plusieurs comptes '
                .'(ids entre parenthèses), change ou supprime les doublons puis relance la migration. '
                .$duplicates->map(fn ($same, $email) => $email.' ('.$same->pluck('id')->implode(', ').')')->implode(' ; ')
            );
        }

        DB::transaction(function () use ($users) {
            foreach ($users as $user) {
                if ($user->email !== Str::lower($user->email)) {
                    DB::table('users')->where('id', $user->id)->update(['email' => Str::lower($user->email)]);
                }
            }
        });
    }

    /** The capitals typed at the time are not kept anywhere: nothing to put back. */
    public function down(): void {}
};
