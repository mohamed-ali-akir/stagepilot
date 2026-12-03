<?php

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

// One PHP process serves every request of the test run: Livewire would keep the @assets of a page rendered by an
// earlier test (with the nonce of that request). A real request always starts from an empty state.
beforeEach(fn () => Livewire::flushState());

/**
 * Audit finding SP-01: no HTTP security header was sent (clickjacking, MIME sniffing, no CSP, no HSTS).
 */
function cspOf(TestResponse $response, string $header = 'Content-Security-Policy'): array
{
    $directives = [];
    foreach (array_filter(array_map('trim', explode(';', (string) $response->headers->get($header)))) as $directive) {
        [$name, $value] = array_pad(explode(' ', $directive, 2), 2, '');
        $directives[$name] = $value;
    }

    return $directives;
}

it('sends the security headers on every kind of response', function (string $method, string $uri, int $status) {
    $response = $this->call($method, $uri, server: ['HTTP_ACCEPT' => 'application/json, text/html']);

    $response->assertStatus($status)
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
        ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
        ->assertHeader('Content-Security-Policy');
    expect($response->headers->get('Permissions-Policy'))->toContain('camera=()', 'microphone=()', 'geolocation=()');
})->with([
    'public page' => ['GET', '/', 200],
    'login form' => ['GET', '/login', 200],
    'API refusal' => ['GET', '/api/v1/stats', 401],
    'error page' => ['GET', '/page-qui-n-existe-pas', 404],
    'JSON refusal of a page' => ['GET', '/dashboard', 401],
]);

it('sends them on a redirect', function () {
    $this->get('/dashboard')
        ->assertRedirect(route('login'))
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Content-Security-Policy');
});

it('sends them on the answers given before the request reaches the application', function () {
    // the CORS preflight is answered by a middleware, the maintenance page by another: both run before the routes
    $this->call('OPTIONS', '/api/v1/stats', server: ['HTTP_ORIGIN' => 'https://autre-site.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET'])
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy');

    $this->artisan('down');
    try {
        $this->get('/')
            ->assertStatus(503)
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy');
    } finally {
        $this->artisan('up');
    }
});

it('leaves Laravel\'s own error page readable while debugging (APP_DEBUG, never online)', function () {
    Route::get('/_test/boom', fn () => throw new RuntimeException('boom'));

    config(['app.debug' => true]);
    $this->get('/_test/boom')
        ->assertStatus(500)
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeader('X-Frame-Options', 'DENY');

    config(['app.debug' => false]);
    $this->get('/_test/boom')->assertStatus(500)->assertHeader('Content-Security-Policy');
});

it('forbids framing, plugins, foreign form targets and inline scripts without the nonce of the request', function () {
    $csp = cspOf($this->get('/login'));

    expect($csp['default-src'])->toBe("'self'")
        ->and($csp['frame-ancestors'])->toBe("'none'")
        ->and($csp['object-src'])->toBe("'none'")
        ->and($csp['base-uri'])->toBe("'self'")
        ->and($csp['form-action'])->toBe("'self'")
        ->and($csp['script-src'])->toMatch("/^'self' 'nonce-[A-Za-z0-9]{40}' 'unsafe-eval'$/")
        ->and($csp['script-src'])->not->toContain("'unsafe-inline'");
});

it('puts the nonce of the policy on every script of a Livewire page (Livewire, Flux, Vite)', function () {
    $response = $this->actingAs(student())->get(route('dashboard'))->assertOk();

    preg_match("/'nonce-([A-Za-z0-9]{40})'/", cspOf($response)['script-src'], $nonce);
    preg_match_all('/<script\b[^>]*>/', (string) $response->getContent(), $scripts);

    expect($scripts[0])->not->toBeEmpty();
    foreach ($scripts[0] as $script) {
        expect($script)->toContain('nonce="'.$nonce[1].'"');
    }
});

it('puts the nonce on the scripts of the Vue pages too', function () {
    $response = $this->actingAs(student())->get(route('board'))->assertOk();

    preg_match("/'nonce-([A-Za-z0-9]{40})'/", cspOf($response)['script-src'], $nonce);
    preg_match_all('/<script\b[^>]*>/', (string) $response->getContent(), $scripts);

    foreach ($scripts[0] as $script) {
        expect($script)->toContain('nonce="'.$nonce[1].'"');
    }
});

it('uses a new nonce for each response', function () {
    $first = cspOf($this->get('/login'))['script-src'];
    $second = cspOf($this->get('/login'))['script-src'];

    expect($first)->not->toBe($second);
});

it('sends HSTS over HTTPS only (a browser ignores it over HTTP, and local development has no certificate)', function () {
    $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');

    $response = $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    expect(cspOf($response))->toHaveKey('upgrade-insecure-requests');
});

it('can run the policy in report-only mode, without blocking anything', function () {
    config(['stagepilot.security_headers.csp_report_only' => true]);

    $response = $this->get('/login')
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeader('Content-Security-Policy-Report-Only');
    expect(cspOf($response, 'Content-Security-Policy-Report-Only'))->toHaveKey('script-src');
});

it('lets the Vite development server in while « npm run dev » is running, and only then', function () {
    $hot = public_path('hot-security-test');
    file_put_contents($hot, "http://localhost:5173\n");
    try {
        expect(SecurityHeaders::devServerSources($hot))->toBe(['http://localhost:5173', 'ws://localhost:5173'])
            ->and(SecurityHeaders::devServerSources($hot.'-missing'))->toBe([]);

        // Node often makes Vite listen on the IPv6 address of localhost, which a policy cannot name:
        // the whole scheme is then allowed, during development only
        file_put_contents($hot, "http://[::1]:5173\n");
        expect(SecurityHeaders::devServerSources($hot))->toBe(['http:', 'ws:']);
    } finally {
        unlink($hot);
    }
});
