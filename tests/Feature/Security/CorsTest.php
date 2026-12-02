<?php

/**
 * Audit finding SP-06: Laravel's default CORS settings answered « Access-Control-Allow-Origin: * » on /api/*.
 * The API is only used by the Vue module of the same site and by scripts (which ignore CORS): no other website
 * has a reason to read its answers from a visitor's browser.
 */
it('does not let another website read the API from a browser', function () {
    $this->getJson('/api/v1/stats', ['Origin' => 'https://autre-site.example'])
        ->assertUnauthorized()
        ->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('does not approve the preflight request of another website', function () {
    $response = $this->call('OPTIONS', '/api/v1/applications/1/status', server: [
        'HTTP_ORIGIN' => 'https://autre-site.example',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'PATCH',
    ]);

    $response->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('can allow a chosen website (CORS_ALLOWED_ORIGINS), and only that one', function () {
    config(['cors.allowed_origins' => ['https://front.example']]);

    $this->getJson('/api/v1/stats', ['Origin' => 'https://front.example'])
        ->assertHeader('Access-Control-Allow-Origin', 'https://front.example');
    // with a single allowed origin the header always names that origin: the browser of another website refuses it
    $other = $this->getJson('/api/v1/stats', ['Origin' => 'https://autre-site.example']);
    expect($other->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://autre-site.example')->not->toBe('*');
});

it('never sends the session cookie rights to another website', function () {
    config(['cors.allowed_origins' => ['https://front.example']]);

    $this->getJson('/api/v1/stats', ['Origin' => 'https://front.example'])
        ->assertHeaderMissing('Access-Control-Allow-Credentials');
});
