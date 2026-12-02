<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;

/**
 * Audit finding SP-10: the links written in the emails (new password, address confirmation) were built from
 * the Host header of the request. A request sent with « Host: site-pirate.example » made the application email
 * the student a link to that site, carrying the reset token: clicking it handed the account over.
 */
beforeEach(function () {
    Notification::fake();
    config(['app.url' => 'https://stagepilot.example']);
});

it('writes the reset link with the address of the site, whatever Host header the request carried', function () {
    $user = User::factory()->create();

    $this->post('http://site-pirate.example/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $url = $notification->toMail($user)->actionUrl;

        expect($url)->toStartWith('https://stagepilot.example/reset-password/'.$notification->token)
            ->and($url)->not->toContain('site-pirate.example')
            ->and($url)->toContain('email='.urlencode($user->email));

        return true;
    });
});

it('writes the address confirmation link with the address of the site too, and the link still works', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->post('http://site-pirate.example/email/verification-notification');

    $url = null;
    Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification) use ($user, &$url) {
        $url = $notification->toMail($user)->actionUrl;

        return true;
    });
    expect($url)->toStartWith('https://stagepilot.example/email/verify/'.$user->id.'/')
        ->and($url)->not->toContain('site-pirate.example');

    // the signature covers the address of the site: the link is valid there, and only there
    $this->actingAs($user)->get($url)->assertRedirect();
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('keeps building the other URLs of a request from that request', function () {
    // only the emailed links are pinned: the pages keep answering on the address they were asked on
    $this->get('http://localhost/login')->assertOk()->assertSee('http://localhost/login', false);
});
