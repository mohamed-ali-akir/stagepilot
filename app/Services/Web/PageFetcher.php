<?php

namespace App\Services\Web;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * Downloads web pages like a normal browser would, without ever throwing:
 * an unreachable page simply gives an empty result.
 */
class PageFetcher
{
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

    /**
     * Pages already downloaded during this request (the same page is often needed twice).
     *
     * @var array<string, array{url: string, html: string}>
     */
    private array $cache = [];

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
            return $this->cache[$url] = $result;
        }
        // The certificate is always checked: without it, anybody on the way could change the page,
        // and with it the email address the application writes to.
        try {
            $response = Http::withHeaders(['User-Agent' => self::USER_AGENT, 'Accept-Language' => 'fr-FR,fr;q=0.9'])
                ->timeout(12)
                ->connectTimeout(8)
                ->withOptions(['allow_redirects' => self::redirectPolicy()])
                ->withMiddleware($this->pinCheckedIp())
                ->get($url);
            $finalUrl = (string) ($response->effectiveUri() ?? $url);
            $result = ['url' => $finalUrl, 'html' => $response->successful() ? $response->body() : ''];
        } catch (\Throwable) {
            // unreachable page, invalid certificate or redirect refused: an empty result
        }

        return $this->cache[$url] = $result;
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

    /** False for private (10/8, 192.168/16...), loopback, link-local (cloud metadata 169.254.169.254) and reserved IPs. */
    private static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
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
