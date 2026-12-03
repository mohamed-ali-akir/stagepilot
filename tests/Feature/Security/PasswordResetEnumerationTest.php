<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

/**
 * Audit finding SP-04: « mot de passe oublié » answered « aucun utilisateur trouvé » for an unknown address,
 * so anybody could learn which email addresses have an account.
 */
beforeEach(fn () => Notification::fake());

it('answers the same thing whether the address has an account or not', function () {
    $user = User::factory()->create();

    $known = $this->from('/forgot-password')->post(route('password.email'), ['email' => $user->email]);
    $knownStatus = session('status');
    $unknown = $this->from('/forgot-password')->post(route('password.email'), ['email' => 'inconnu@example.com']);

    $unknown->assertRedirect('/forgot-password')->assertSessionHasNoErrors();
    expect($unknown->status())->toBe($known->status())
        ->and(session('status'))->toBe($knownStatus)
        ->and($knownStatus)->toContain('Si un compte existe');

    Notification::assertSentTo($user, ResetPassword::class);
    Notification::assertCount(1);
});

it('answers the same thing in JSON', function () {
    $user = User::factory()->create();

    $known = $this->postJson(route('password.email'), ['email' => $user->email]);
    $unknown = $this->postJson(route('password.email'), ['email' => 'inconnu@example.com']);

    $unknown->assertOk();
    expect($unknown->json())->toBe($known->json());
});

it('does not reveal an account by the « wait before retrying » message either', function () {
    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);
    // a second request within the minute is refused by the password broker for an existing account only
    $this->from('/forgot-password')->post(route('password.email'), ['email' => $user->email])
        ->assertRedirect('/forgot-password')
        ->assertSessionHasNoErrors();

    Notification::assertCount(1);
});

it('still refuses a badly written address with a validation error', function () {
    $this->post(route('password.email'), ['email' => 'pas-une-adresse'])->assertSessionHasErrors('email');
});

it('does not reveal an account through the new password form either', function () {
    $user = User::factory()->create();
    $form = ['token' => 'faux-jeton', 'password' => 'un-nouveau-mot-de-passe', 'password_confirmation' => 'un-nouveau-mot-de-passe'];

    $message = 'Ce jeton de réinitialisation du mot de passe n\'est pas valide.';
    foreach ([$user->email, 'inconnu@example.com'] as $email) {
        $this->from('/reset-password/faux-jeton')->post(route('password.update'), [...$form, 'email' => $email])
            ->assertRedirect('/reset-password/faux-jeton')
            ->assertSessionHasErrors(['email' => $message]);
    }

    expect($this->postJson(route('password.update'), [...$form, 'email' => 'inconnu@example.com'])->json())
        ->toBe($this->postJson(route('password.update'), [...$form, 'email' => $user->email])->json());
});
