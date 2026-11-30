<?php

use App\Services\Web\PageFetcher;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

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

// DNS rebinding: a name can answer a public IP to the check, then 127.0.0.1 to curl a moment later.
// So the DNS is asked once per address, and curl connects to the IPs that were checked.

/** A PageFetcher whose DNS answers come from a list (a name missing from the list does not resolve). */
function fetcherWithDns(array $dns): PageFetcher
{
    return new class($dns) extends PageFetcher
    {
        public function __construct(private array $dns) {}

        protected function publicIps(string $host): array
        {
            return $this->dns[$host] ?? [];
        }
    };
}

it('pins curl to the checked IPs, for the first address and for every redirect', function () {
    $pins = [];
    Http::fake(function ($request, array $options) use (&$pins) {
        $pins[] = $options['curl'][CURLOPT_RESOLVE] ?? null;

        return count($pins) === 1
            ? Http::response('', 302, ['Location' => 'https://autre.test:8443/contact'])
            : Http::response('<p>ok</p>');
    });

    $page = fetcherWithDns(['kiwo.test' => ['93.184.215.14'], 'autre.test' => ['93.184.215.15', '93.184.215.16']])
        ->fetch('https://kiwo.test/');

    expect($page['html'])->toBe('<p>ok</p>')
        ->and($pins)->toBe([['kiwo.test:443:93.184.215.14'], ['autre.test:8443:93.184.215.15,93.184.215.16']]);
});

it('sends nothing for a name that does not resolve or that resolves to a private address', function () {
    Http::fake();

    expect(fetcherWithDns([])->fetch('https://interne.test/')['html'])->toBe('');
    Http::assertNothingSent();

    $fetcher = new class extends PageFetcher
    {
        public function ips(string $host): array
        {
            return $this->publicIps($host);
        }
    };
    expect($fetcher->ips('localhost'))->toBe([])
        ->and($fetcher->ips('nexiste-pas.invalid'))->toBe([]);
});

it('makes curl connect to the pinned IP instead of asking the DNS again', function () {
    $root = sys_get_temp_dir().'/stagepilot-pin-'.uniqid();
    mkdir($root);
    file_put_contents($root.'/index.html', '<p>served through the pinned address</p>');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $root]);
    $server->start();

    try {
        for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', $port); $i++) {
            usleep(100_000);
        }
        // "pinned.test" is a reserved name that no DNS resolves: only the pinned IP can lead to this server
        $page = fetcherWithDns(['pinned.test' => ['127.0.0.1']])->fetch('http://pinned.test:'.$port.'/');
    } finally {
        $server->stop();
        unlink($root.'/index.html');
        rmdir($root);
    }

    expect($page['html'])->toContain('served through the pinned address');
});
