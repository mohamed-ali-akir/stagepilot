<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The limits per IP address (login, demo button, API) rely on $request->ip(): a visitor must not be able
// to choose it with a fake X-Forwarded-For header.
beforeEach(function () {
    Route::get('/_test/ip', fn (Request $request) => $request->ip());
});

it('trusts no proxy by default', function () {
    expect((require config_path('trustedproxy.php'))['proxies'])->toBeNull();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeader('X-Forwarded-For', '198.51.100.1')
        ->get('/_test/ip')
        ->assertSeeText('203.0.113.7');
});

it('reads the proxies from TRUSTED_PROXIES', function () {
    // env() reads $_SERVER first, where .env (TRUSTED_PROXIES= copied from .env.example) has already put an empty value
    $saved = [$_SERVER['TRUSTED_PROXIES'] ?? null, $_ENV['TRUSTED_PROXIES'] ?? null];
    $_SERVER['TRUSTED_PROXIES'] = $_ENV['TRUSTED_PROXIES'] = '10.0.0.0/8, 192.0.2.10';
    try {
        expect((require config_path('trustedproxy.php'))['proxies'])->toBe('10.0.0.0/8, 192.0.2.10');
    } finally {
        unset($_SERVER['TRUSTED_PROXIES'], $_ENV['TRUSTED_PROXIES']);
        if ($saved[0] !== null) {
            $_SERVER['TRUSTED_PROXIES'] = $saved[0];
        }
        if ($saved[1] !== null) {
            $_ENV['TRUSTED_PROXIES'] = $saved[1];
        }
    }
});

it('takes the visitor address from a declared proxy only', function (string $remote, string $seen) {
    config(['trustedproxy.proxies' => '10.0.0.0/8']);

    $this->withServerVariables(['REMOTE_ADDR' => $remote])
        ->withHeader('X-Forwarded-For', '198.51.100.1')
        ->get('/_test/ip')
        ->assertSeeText($seen);
})->with([
    'declared proxy' => ['10.1.2.3', '198.51.100.1'],
    'anybody else' => ['203.0.113.7', '203.0.113.7'],
]);
