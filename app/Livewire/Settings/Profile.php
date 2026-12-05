<?php

namespace App\Livewire\Settings;

use App\Concerns\BlocksDemoAccount;
use App\Concerns\ProfileValidationRules;
use Flux\Flux;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('Paramètres du profil')]
class Profile extends Component
{
    use BlocksDemoAccount, ProfileValidationRules;

    public string $name = '';

    public string $email = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();
        // one address, one account: « Prenom@Gmail.com » is the same mailbox as « prenom@gmail.com »
        $this->email = Str::lower(trim($this->email));

        $validated = $this->validate($this->profileRules($user->id));

        $user->fill($validated);

        // an address saved before it was put in lower case (« Prenom.Nom@Ecole.fr ») is the same mailbox once
        // lowered: it is stored in lower case, but the verification and the app password stay
        $emailChanged = Str::lower((string) $user->getOriginal('email')) !== $user->email;
        if ($emailChanged) {
            $user->email_verified_at = null;
            // a Gmail app password belongs to one Google account: the old one must not be used with the new address
            $user->gmail_app_password = null;
        }

        $user->save();

        Flux::toast(variant: 'success', text: $emailChanged
            ? 'Profil mis à jour. Ton mot de passe d\'application Gmail a été retiré : ajoute celui de la nouvelle adresse dans le questionnaire.'
            : __('Profile updated.'));
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        // each click sends a real email, to an address the student just typed (maybe somebody else's):
        // 3 every 10 minutes at most, like the test email of the dashboard
        if (! RateLimiter::attempt('verification-resend:'.$user->id, 3, fn () => true, 600)) {
            Flux::toast(variant: 'warning', text: 'Déjà 3 liens envoyés : réessaie dans 10 minutes.');

            return;
        }

        $user->sendEmailVerificationNotification();

        Flux::toast(text: __('A new verification link has been sent to your email address.'));
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        $user = Auth::user();

        return $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail();
    }

    #[Computed]
    public function showDeleteUser(): bool
    {
        $user = Auth::user();

        return ! $user instanceof MustVerifyEmail || $user->hasVerifiedEmail();
    }
}
