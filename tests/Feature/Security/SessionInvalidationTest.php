<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;

/**
 * Audit finding SP-05: after a password change (or a reset by email), the sessions already open on other
 * devices stayed valid. Somebody who had stolen a session kept the access the student thought was closed.
 */
function logInOnADevice(User $user, string $password = 'password'): void
{
    test()->post(route('login.store'), ['email' => $user->email, 'password' => $password])->assertRedirect();
    test()->get(route('dashboard'))->assertOk();
}

/** A new HTTP request reads the account again: the test client would otherwise keep the user loaded before. */
function nextRequest(): void
{
    Auth::forgetGuards();
}

it('closes the session of a device when the password is changed somewhere else', function () {
    $user = student();
    logInOnADevice($user);

    // the student changes the password from another device
    User::find($user->id)->update(['password' => 'un-nouveau-mot-de-passe']);
    nextRequest();

    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});

it('closes the session of a device when the password is reset by email', function () {
    Notification::fake();
    $user = student();
    logInOnADevice($user);

    // on another device, not logged in: « mot de passe oublié », then the link received by email
    $token = null;
    app('auth.password.broker')->sendResetLink(['email' => $user->email]);
    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use (&$token) {
        $token = $notification->token;

        return true;
    });
    app('auth.password.broker')->reset(
        ['email' => $user->email, 'token' => $token, 'password' => 'un-nouveau-mot-de-passe', 'password_confirmation' => 'un-nouveau-mot-de-passe'],
        fn (User $user, string $password) => $user->forceFill(['password' => $password])->save(),
    );
    nextRequest();

    $this->get(route('dashboard'))->assertRedirect(route('login'));
});

it('keeps the session of the device that changes the password', function () {
    // stands for the Livewire request of the « Sécurité » page: any request of the web group
    Route::middleware('web')->post('/_test/change-password', function () {
        Auth::user()->update(['password' => 'un-nouveau-mot-de-passe']);

        return 'ok';
    });
    $user = student();
    logInOnADevice($user);

    $this->post('/_test/change-password')->assertOk();
    nextRequest();

    $this->get(route('dashboard'))->assertOk();
    $this->assertAuthenticatedAs($user);
});

it('leaves a session alone while the password does not change', function () {
    $user = student();
    logInOnADevice($user);

    User::find($user->id)->update(['name' => 'Autre Nom']);
    nextRequest();

    $this->get(route('dashboard'))->assertOk();
});
