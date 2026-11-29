<?php

use App\Services\Web\PageFetcher;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;

// The addresses read by the application come from public directories and from links found on sites:
// none of them may lead to this server or its local network (SSRF).
it('only accepts http(s) addresses of public servers', function (string $url, bool $public) {
    expect(PageFetcher::isPublicUrl($url))->toBe($public);
})->with([
    'public IP' => ['https://93.184.215.14/', true],
    'name that does not resolve' => ['https://nexiste-pas.invalid/', true],
    'loopback' => ['http://127.0.0.1:8000/', false],
    'localhost' => ['http://localhost/', false],
    'cloud metadata' => ['http://169.254.169.254/latest/meta-data/', false],
    'private network' => ['http://192.168.1.10/admin', false],
    'loopback IPv6' => ['http://[::1]/', false],
    'user info before a private host' => ['http://kiwo.fr@10.0.0.5/', false],
    'file' => ['file:///etc/passwd', false],
    'ftp' => ['ftp://93.184.215.14/', false],
]);

it('never sends a request to a private address', function () {
    Http::fake();

    expect((new PageFetcher)->fetch('http://169.254.169.254/latest/meta-data/')['html'])->toBe('');
    Http::assertNothingSent();
});

it('does not retry without checking the certificate when TLS fails', function () {
    Http::fakeSequence()
        ->pushFailedConnection('cURL error 60: SSL certificate problem: self-signed certificate')
        ->push('<p>page servie sans certificat valide</p>');

    expect((new PageFetcher)->fetch('https://93.184.215.14/')['html'])->toBe('');
    Http::assertSentCount(1);
});

it('refuses a redirect to a private address, follows a public one', function (string $location, bool $followed) {
    $mock = new MockHandler([new Response(302, ['Location' => $location]), new Response(200, [], 'ok')]);
    $client = new Client(['handler' => HandlerStack::create($mock), 'allow_redirects' => PageFetcher::redirectPolicy()]);

    $request = fn () => $client->get('https://93.184.215.14/')->getBody()->getContents();

    $followed ? expect($request())->toBe('ok') : expect($request)->toThrow(RuntimeException::class, 'non publique');
})->with([
    'to the metadata service' => ['http://169.254.169.254/latest/meta-data/', false],
    'to localhost' => ['http://localhost:8080/', false],
    'to another public server' => ['https://93.184.215.15/', true],
]);
