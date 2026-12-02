<?php

namespace App\Concerns;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * @return array<int, Password|ValidationRule|array<mixed>|string>
     */
    protected function passwordRules(): array
    {
        return ['required', 'string', Password::default(), 'confirmed'];
    }

    /**
     * Get the validation rules used to validate the current password.
     *
     * @return array<int, Password|ValidationRule|array<mixed>|string>
     */
    protected function currentPasswordRules(): array
    {
        return ['required', 'string', 'current_password'];
    }

    /**
     * To call before comparing the current password: 5 tries a minute per account, the right ones included.
     * Somebody using a stolen session could otherwise guess the password here, try after try.
     *
     * @throws ValidationException
     */
    protected function limitCurrentPasswordTries(string $field): void
    {
        if (! RateLimiter::attempt('current-password:'.Auth::id(), 5, fn () => true)) {
            throw ValidationException::withMessages([$field => 'Trop d\'essais : attends une minute avant de réessayer.']);
        }
    }
}
