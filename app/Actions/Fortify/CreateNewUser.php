<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        // one address, one account, like the profile page: « Prenom@Gmail.com » is the same mailbox as « prenom@gmail.com »
        if (is_string($input['email'] ?? null)) {
            $input['email'] = Str::lower(trim($input['email']));
        }

        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->after(function ($validator) use ($input) {
            // Online, anyone could sign up and send emails: only invited addresses may (empty list = open, for local dev)
            $invited = config('stagepilot.invited_emails');
            if ($invited && ! in_array($input['email'] ?? '', $invited, true)) {
                $validator->errors()->add('email', 'Inscription sur invitation : demande à l\'administrateur d\'ajouter ton adresse.');
            }
        })->validate();

        // never verified here, even for an invited address: whoever knows an invited address could otherwise take the
        // account before its owner; Fortify sends the confirmation link, the app stays locked until it is clicked
        return User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);
    }
}
