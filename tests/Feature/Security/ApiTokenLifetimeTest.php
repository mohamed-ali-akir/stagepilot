<?php

/**
 * Audit finding SP-08: the artisan command gives every token an expiry date, but Sanctum itself had no limit:
 * a token created any other way (tinker, a future screen) stayed valid for ever.
 */
it('refuses a token without an expiry date once it is a year old', function () {
    $user = student();
    $token = $user->createToken('sans-date')->plainTextToken;

    $this->withToken($token)->getJson('/api/v1/stats')->assertOk();

    $this->travel(366)->days();
    auth()->forgetGuards();

    $this->withToken($token)->getJson('/api/v1/stats')->assertUnauthorized();
});

it('still accepts such a token before that', function () {
    $user = student();
    $token = $user->createToken('sans-date')->plainTextToken;

    $this->travel(300)->days();

    $this->withToken($token)->getJson('/api/v1/stats')->assertOk();
});

it('keeps the shorter expiry date chosen with the command', function () {
    $user = student();
    $token = $user->createToken('court', ['read'], now()->addDays(30))->plainTextToken;

    $this->travel(31)->days();

    $this->withToken($token)->getJson('/api/v1/stats')->assertUnauthorized();
});
