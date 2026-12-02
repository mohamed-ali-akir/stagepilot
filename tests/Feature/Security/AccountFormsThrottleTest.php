<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

/**
 * Audit finding SP-03: the login form was limited (5 tries a minute) but not the three other public forms.
 * A robot could ask for thousands of reset emails, create accounts in a loop, or try reset tokens without limit.
 */
beforeEach(fn () => Notification::fake());

it('limits each public account form to 6 requests a minute per visitor', function (string $route, array $form) {
    for ($i = 0; $i < 6; $i++) {
        expect($this->post(route($route), $form)->status())->not->toBe(429);
    }

    $this->post(route($route), $form)->assertTooManyRequests();
})->with([
    'forgotten password' => ['password.email', ['email' => 'quelquun@example.com']],
    'new password' => ['password.update', ['token' => 'faux-jeton', 'email' => 'quelquun@example.com', 'password' => 'x', 'password_confirmation' => 'x']],
    'sign-up' => ['register.store', ['name' => 'Robot', 'email' => 'pas-une-adresse', 'password' => 'x', 'password_confirmation' => 'y']],
]);

it('counts each form and each visitor apart', function () {
    for ($i = 0; $i < 6; $i++) {
        $this->post(route('password.email'), ['email' => 'quelquun@example.com']);
    }
    $this->post(route('password.email'), ['email' => 'quelquun@example.com'])->assertTooManyRequests();

    // another form, same visitor
    expect($this->post(route('register.store'), ['email' => 'pas-une-adresse'])->status())->not->toBe(429);
    // same form, another visitor
    expect($this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post(route('password.email'), ['email' => 'quelquun@example.com'])->status())->not->toBe(429);
});

it('does not limit the display of the forms, nor the other pages', function (string $uri) {
    for ($i = 0; $i < 8; $i++) {
        $this->get($uri)->assertOk();
    }
})->with(['/forgot-password', '/register', '/login']);

it('still lets a student ask for a reset link and receive it', function () {
    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();

    Notification::assertSentTo($user, ResetPassword::class);
});

it('limits the password asked again before the security settings, where a stolen session could try passwords', function () {
    $this->actingAs(User::factory()->create());

    for ($i = 0; $i < 6; $i++) {
        $this->post(route('password.confirm.store'), ['password' => 'essai-'.$i])->assertSessionHasErrors();
    }

    $this->post(route('password.confirm.store'), ['password' => 'essai-7'])->assertTooManyRequests();
});
