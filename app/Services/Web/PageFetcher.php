<?php

namespace App\Services\Web;

use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\StreamWrapper;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * Downloads web pages like a normal browser would, without ever throwing:
 * an unreachable page simply gives an empty result.
 */
class PageFetcher
{
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

    /** A company page bigger than this is not a normal page: it is refused like an unreachable one. */
    public const MAX_PAGE_BYTES = 2_000_000;

    /** The cache lives for the whole preparation job: it keeps the most recent pages, within these limits. */
    public const MAX_CACHE_PAGES = 30;

    public const MAX_CACHE_BYTES = 10_000_000;

    /**
     * Pages already downloaded during this request (the same page is often needed twice).
     *
     * @var array<string, array{url: string, html: string}>
     */
    private array $cache = [];

    /** Total size of the HTML kept in the cache. */
    private int $cacheBytes = 0;

    /**
     * @return array{url: string, html: string} final URL after redirects, and the HTML ('' if it failed)
     */
    public function fetch(string $url): array
    {
        if (! str_starts_with($url, 'http')) {
            $url = 'https://'.$url;
        }
        if (isset($this->cache[$url])) {
            return $this->cache[$url];
        }

        $result = ['url' => $url, 'html' => ''];
        // The address comes from a public directory or from a link found on a site: it must lead to a public web
        // server, never to this server or its local network, not even after a redirect (SSRF).
        if (! self::isPublicUrl($url)) {
            return $this->remember($url, $result);
        }
        // The certificate is always checked: without it, anybody on the way could change the page,
        // and with it the email address the application writes to.
        // The size is bounded while downloading, so a huge page never fills the memory or the disk of the worker:
        // curl stops as soon as the announced or received size goes over the limit ("progress"), and the body
        // goes to a bounded temporary stream ("sink", see boundedSink()). Never "stream" here: with the "curl"
        // option it sends the request to a handler that refuses it.
        try {
            $response = Http::withHeaders(['User-Agent' => self::USER_AGENT, 'Accept-Language' => 'fr-FR,fr;q=0.9'])
                ->timeout(12)
                ->connectTimeout(8)
                ->withOptions([
                    'allow_redirects' => self::redirectPolicy(),
                    'progress' => fn (int $total, int $received) => $total > self::MAX_PAGE_BYTES || $received > self::MAX_PAGE_BYTES,
                ])
                ->withMiddleware($this->pinCheckedIp())
                ->withMiddleware(self::boundedSink())
                ->get($url);
            $finalUrl = (string) ($response->effectiveUri() ?? $url);
            $result = ['url' => $finalUrl, 'html' => $response->successful() ? self::toUtf8(self::boundedBody($response->toPsrResponse()->getBody())) : ''];
        } catch (\Throwable) {
            // unreachable page, invalid certificate, redirect refused or page too big: an empty result
        }

        return $this->remember($url, $result);
    }

    /**
     * Guzzle middleware run before each request, the first one and every redirect: a new temporary stream that
     * refuses to grow past MAX_PAGE_BYTES + 1, so curl stops there. "progress" only sees the bytes on the wire:
     * a small compressed page that inflates to gigabytes is stopped here. A new stream for each redirect, or the
     * body of the redirect would stay mixed with the page.
     */
    private static function boundedSink(): callable
    {
        return fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler) {
            $temporary = Utils::streamFor(Utils::tryFopen('php://temp', 'w+'));
            $options['sink'] = StreamWrapper::getResource(new DroppingStream($temporary, self::MAX_PAGE_BYTES + 1));

            return $handler($request, $options);
        };
    }

    /** At most MAX_PAGE_BYTES of the body: '' if it is bigger (a page cut in the middle could mislead). */
    private static function boundedBody(StreamInterface $body): string
    {
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $html = Utils::copyToString($body, self::MAX_PAGE_BYTES + 1);

        return strlen($html) > self::MAX_PAGE_BYTES ? '' : $html;
    }

    /**
     * Keeps a page in the cache, then forgets the oldest ones beyond MAX_CACHE_PAGES or MAX_CACHE_BYTES.
     *
     * @param  array{url: string, html: string}  $result
     * @return array{url: string, html: string}
     */
    private function remember(string $url, array $result): array
    {
        $this->cache[$url] = $result;
        $this->cacheBytes += strlen($result['html']);
        while (count($this->cache) > self::MAX_CACHE_PAGES || $this->cacheBytes > self::MAX_CACHE_BYTES) {
            $oldest = (string) array_key_first($this->cache);
            $this->cacheBytes -= strlen($this->cache[$oldest]['html']);
            unset($this->cache[$oldest]);
        }

        return $result;
    }

    /**
     * Guzzle's redirect options: at most 5, http(s) only, and each new address is checked like the first one.
     *
     * @return array<string, mixed>
     */
    public static function redirectPolicy(): array
    {
        return [
            'max' => 5,
            'protocols' => ['http', 'https'],
            'on_redirect' => function ($request, $response, UriInterface $uri): void {
                if (! self::isPublicUrl((string) $uri)) {
                    throw new \RuntimeException('redirection vers une adresse non publique refusée');
                }
            },
        ];
    }

    /**
     * Guzzle middleware run before each request, the first one and every redirect: curl is told to connect to
     * the IPs that were just checked (CURLOPT_RESOLVE) instead of asking the DNS again. Without it, a name could
     * answer a public IP to the check, then 127.0.0.1 to curl a moment later (DNS rebinding).
     */
    private function pinCheckedIp(): callable
    {
        return fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler) {
            $uri = $request->getUri();
            $host = trim($uri->getHost(), '[]');
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                // an IP address: no DNS involved, nothing to pin
                if (! self::isPublicIp($host)) {
                    throw new \RuntimeException('adresse non publique refusée');
                }
            } else {
                $ips = $this->publicIps($host);
                // a name that does not resolve is refused here: letting curl resolve it would undo the pinning
                if ($ips === []) {
                    throw new \RuntimeException('adresse non publique ou introuvable refusée');
                }
                $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
                $options['curl'][CURLOPT_RESOLVE] = [$host.':'.$port.':'.implode(',', $ips)];
            }

            return $handler($request, $options);
        };
    }

    /**
     * IPv4 addresses of a name: [] if it does not resolve, or if one of them is not public.
     *
     * @return list<string>
     */
    protected function publicIps(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];

        return in_array(false, array_map(self::isPublicIp(...), $ips), true) ? [] : $ips;
    }

    /**
     * True for an http(s) address whose host is a public IP, or a name that only resolves to public IPs.
     * A name that does not resolve is accepted: the request will fail on its own.
     */
    public static function isPublicUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! isset($parts['scheme'], $parts['host']) || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return false;
        }

        $host = trim($parts['host'], '[]');
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    /**
     * False for private (10/8, 192.168/16...), loopback, link-local (cloud metadata 169.254.169.254), shared
     * (100.64/10) and reserved IPs. An IPv6 address that carries an IPv4 one (NAT64 64:ff9b::/96, ::/96,
     * translated ::ffff:0:0:0/96; the mapped ::ffff:0:0/96 is already refused by PHP's filter) is judged on that
     * IPv4: PHP sees 64:ff9b::7f00:1 as public, but a NAT64 gateway on the way
     * sends it to 127.0.0.1. The local NAT64 range 64:ff9b:1::/48 is refused whole.
     */
    private static function isPublicIp(string $ip): bool
    {
        // the filter gives the address back only when it passes (false otherwise)
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== $ip) {
            return false;
        }
        $bytes = (string) inet_pton($ip);
        if (strlen($bytes) !== 16) {
            return true;
        }
        if (str_starts_with($bytes, "\x00\x64\xff\x9b\x00\x01")) {
            return false;
        }
        $prefix = substr($bytes, 0, 12);
        if (in_array($prefix, ["\x00\x64\xff\x9b".str_repeat("\x00", 8), str_repeat("\x00", 12), str_repeat("\x00", 8)."\xff\xff\x00\x00"], true)) {
            return self::isPublicIp((string) inet_ntop(substr($bytes, 12)));
        }

        return true;
    }

    /**
     * The page in UTF-8. Many small company sites are still served in ISO-8859-1 / Windows-1252: one « é » in
     * that encoding is an invalid UTF-8 byte, every regular expression in /u mode then fails, and the whole
     * page was read as empty (no text, no email, no proof for a hook). Browsers read both labels as
     * Windows-1252, so that is what is assumed when the bytes are not valid UTF-8.
     */
    public static function toUtf8(string $html): string
    {
        if ($html === '' || mb_check_encoding($html, 'UTF-8')) {
            return $html;
        }

        return mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
    }

    /** Visible text of a page (no scripts, styles or tags). */
    public static function visibleText(string $html): string
    {
        $html = preg_replace('#<(script|style|noscript|svg)[^>]*>.*?</\1>#si', ' ', $html) ?? '';
        $text = html_entity_decode(strip_tags(preg_replace('/<[^>]+>/', ' $0 ', $html) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /**
     * Links of the page that stay on the same site and whose URL matches the pattern.
     *
     * @return list<string>
     */
    public static function sameSiteLinks(string $html, string $baseUrl, string $pattern): array
    {
        $host = parse_url($baseUrl, PHP_URL_HOST);
        preg_match_all('/href=["\']([^"\'#]+)["\']/i', $html, $matches);
        $links = [];
        foreach ($matches[1] as $href) {
            $absolute = self::absoluteUrl(trim($href), $baseUrl);
            if ($absolute && parse_url($absolute, PHP_URL_HOST) === $host && preg_match($pattern, $absolute)) {
                $links[$absolute] = true;
            }
        }

        return array_keys($links);
    }

    public static function absoluteUrl(string $href, string $base): ?string
    {
        if (preg_match('#^(mailto|tel|javascript):#i', $href)) {
            return null;
        }
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        $parts = parse_url($base);
        if (! isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $root = $parts['scheme'].'://'.$parts['host'];
        if (str_starts_with($href, '//')) {
            return $parts['scheme'].':'.$href;
        }
        if (str_starts_with($href, '/')) {
            return $root.$href;
        }
        $dir = isset($parts['path']) ? preg_replace('#/[^/]*$#', '/', $parts['path']) : '/';

        return $root.$dir.$href;
    }

    /** "Kiwo S.A.S" -> "kiwosas" : lower case, no accents, letters and digits only. */
    public static function normalize(?string $text): string
    {
        $ascii = Str::ascii((string) $text);

        return preg_replace('/[^a-z0-9]/', '', strtolower($ascii)) ?? '';
    }
}
