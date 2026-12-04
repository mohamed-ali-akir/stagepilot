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
    // a NAT64 gateway turns these IPv6 addresses into the IPv4 they carry (here 127.0.0.1 and 10.0.0.5)
    'loopback behind NAT64' => ['http://[64:ff9b::7f00:1]/', false],
    'private network behind NAT64' => ['http://[64:ff9b::a00:5]/', false],
    'local NAT64 range' => ['http://[64:ff9b:1::5db8:d70e]/', false],
    'IPv4-compatible loopback' => ['http://[::7f00:1]/', false],
    'translated loopback' => ['http://[::ffff:0:7f00:1]/', false],
    'public server behind NAT64' => ['http://[64:ff9b::5db8:d70e]/', true],
    'public IPv6' => ['http://[2606:4700::1111]/', true],
    'shared address space (CGNAT)' => ['http://100.64.0.1/', false],
    '6to4 address of the loopback' => ['http://[2002:7f00:1::]/', false],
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

// Real requests through curl, to a local "php -S" server (one for the whole file, started on first use).
// "pinned.test" is a reserved name that no DNS resolves: only the pinned IP can lead to this server.

/** Port of the local server; its pages are described in the router below. */
function localServer(): int
{
    if (isset($GLOBALS['pageFetcherServer'])) {
        return $GLOBALS['pageFetcherServer']['port'];
    }

    $root = sys_get_temp_dir().'/stagepilot-pages-'.uniqid();
    mkdir($root);
    file_put_contents($root.'/router.php', <<<'PHP'
        <?php
        set_time_limit(60);
        $size = 3_000_000; // more than PageFetcher::MAX_PAGE_BYTES
        switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
            case '/':
                echo '<p>served through the pinned address</p>';
                break;
            case '/big': // size announced by Content-Length
                header('Content-Length: '.$size);
                echo str_repeat('a', $size);
                break;
            case '/endless': // no announced size, and it never ends: only the received size can stop it
                while (true) {
                    echo str_repeat('a', 65536);
                    flush();
                }
            case '/gzip': // endless too, but compressed: about 1 kB on the wire for each MB of page
                header('Content-Encoding: gzip');
                $deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 9]);
                $chunk = str_repeat('a', 1_000_000);
                while (true) {
                    echo deflate_add($deflate, $chunk, ZLIB_SYNC_FLUSH);
                    flush();
                }
            case '/redirect':
                header('Location: /', true, 302);
                echo str_repeat('r', 1000);
                break;
        }
        PHP);

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, $root.'/router.php'], $root);
    $server->start();
    $server->waitUntil(fn (string $type, string $output) => str_contains($output, 'started'));
    $GLOBALS['pageFetcherServer'] = ['port' => $port, 'process' => $server, 'root' => $root];

    return $port;
}

afterAll(function () {
    if (isset($GLOBALS['pageFetcherServer'])) {
        $GLOBALS['pageFetcherServer']['process']->stop();
        unlink($GLOBALS['pageFetcherServer']['root'].'/router.php');
        rmdir($GLOBALS['pageFetcherServer']['root']);
        unset($GLOBALS['pageFetcherServer']);
    }
});

it('makes curl connect to the pinned IP instead of asking the DNS again', function () {
    $page = fetcherWithDns(['pinned.test' => ['127.0.0.1']])->fetch('http://pinned.test:'.localServer().'/');

    expect($page['html'])->toBe('<p>served through the pinned address</p>');
});

it('keeps only the final page of a redirect', function () {
    $page = fetcherWithDns(['pinned.test' => ['127.0.0.1']])->fetch('http://pinned.test:'.localServer().'/redirect');

    expect($page['html'])->toBe('<p>served through the pinned address</p>');
});

// A huge page (or a small compressed one that inflates) must never fill the memory of the worker.
it('stops downloading a page bigger than the limit, through curl', function (string $path) {
    $port = localServer();
    $memory = memory_get_usage();
    $start = microtime(true);

    $page = fetcherWithDns(['pinned.test' => ['127.0.0.1']])->fetch('http://pinned.test:'.$port.$path);

    expect($page['html'])->toBe('')
        // stopped at the limit: not by the 12 s timeout, nor after gigabytes inflated on the disk
        ->and(microtime(true) - $start)->toBeLessThan(2.0)
        ->and(memory_get_usage() - $memory)->toBeLessThan(PageFetcher::MAX_PAGE_BYTES);
})->with([
    'announced size' => ['/big'],
    'endless page' => ['/endless'],
    'endless compressed page' => ['/gzip'],
]);

it('refuses a page bigger than the limit', function () {
    Http::fake(['*' => Http::response(str_repeat('a', PageFetcher::MAX_PAGE_BYTES + 1))]);

    expect((new PageFetcher)->fetch('https://93.184.215.14/')['html'])->toBe('');
});

it('keeps a page right at the limit', function () {
    Http::fake(['*' => Http::response(str_repeat('a', PageFetcher::MAX_PAGE_BYTES))]);

    expect(strlen((new PageFetcher)->fetch('https://93.184.215.14/')['html']))->toBe(PageFetcher::MAX_PAGE_BYTES);
});

it('reads a page served in ISO-8859-1 / Windows-1252 instead of losing all its text', function () {
    // « Société Kiwo, créée en 1998 » with é as the single byte E9: invalid UTF-8
    Http::fake(['*' => Http::response("<html><body><p>Soci\xE9t\xE9 Kiwo, cr\xE9\xE9e en 1998 \x80 contact@kiwo.test</p></body></html>")]);

    $html = (new PageFetcher)->fetch('https://93.184.215.14/')['html'];

    expect(mb_check_encoding($html, 'UTF-8'))->toBeTrue()
        ->and(PageFetcher::visibleText($html))->toBe('Société Kiwo, créée en 1998 € contact@kiwo.test');
});

it('leaves a UTF-8 page as it is', function () {
    expect(PageFetcher::toUtf8('Société – « été » 😀'))->toBe('Société – « été » 😀');
});

it('bounds the size of the cache', function () {
    Http::fake(fn ($request) => Http::response(str_repeat('a', 1_000_000)));
    $fetcher = new PageFetcher;

    // 13 pages of 1 MB: only the last 10 stay (MAX_CACHE_BYTES)
    for ($i = 0; $i <= 12; $i++) {
        $fetcher->fetch('https://93.184.215.14/'.$i);
    }
    $fetcher->fetch('https://93.184.215.14/12');
    Http::assertSentCount(13);

    $fetcher->fetch('https://93.184.215.14/0');
    Http::assertSentCount(14);
});

it('bounds the number of pages in the cache', function () {
    Http::fake(fn ($request) => Http::response('<p>petite</p>'));
    $fetcher = new PageFetcher;

    for ($i = 0; $i <= PageFetcher::MAX_CACHE_PAGES; $i++) {
        $fetcher->fetch('https://93.184.215.14/'.$i);
    }
    $fetcher->fetch('https://93.184.215.14/'.PageFetcher::MAX_CACHE_PAGES);
    Http::assertSentCount(PageFetcher::MAX_CACHE_PAGES + 1);

    $fetcher->fetch('https://93.184.215.14/0');
    Http::assertSentCount(PageFetcher::MAX_CACHE_PAGES + 2);
});
