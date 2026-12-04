<?php

namespace App\Services\Hooks;

use App\Models\Company;
use App\Services\Web\PageFetcher;

/**
 * The anti-invention safeguard: a hook is only accepted if the excerpt it relies on
 * is found, word for word, on a page of the company's own website.
 */
class HookVerifier
{
    public function __construct(private HookRules $rules, private PageFetcher $fetcher) {}

    /**
     * @return list<string> problems (empty = accepted)
     */
    public function check(Company $company, string $hook, string $excerpt, string $url): array
    {
        $problems = $this->rules->problems($hook, $company->name);

        if (mb_strlen(PageFetcher::normalize($excerpt)) < 25) {
            $problems[] = 'extrait du site trop court ou absent (preuve obligatoire)';

            return $problems;
        }
        // the address is written by the AI and kept with the hook (proof_url, 255 characters)
        if (strlen($url) > 255) {
            $problems[] = 'adresse de la preuve trop longue';

            return $problems;
        }
        // the address becomes a link on the review page: a web address only, never "javascript:" or "data:"
        if (! preg_match('#^https?://#i', $url)) {
            $problems[] = 'adresse de la preuve invalide (http ou https)';

            return $problems;
        }
        if (! $company->website || ! $this->sameSite($url, $company->website)) {
            $problems[] = 'la preuve doit venir du site de l\'entreprise';

            return $problems;
        }

        $page = PageFetcher::visibleText($this->fetcher->fetch($url)['html']);
        if (! str_contains(PageFetcher::normalize($page), PageFetcher::normalize($excerpt))) {
            $problems[] = 'extrait introuvable sur la page : accroche peut-être inventée';
        } elseif (! array_intersect($this->rules->significantWords($hook), $this->rules->significantWords($excerpt))) {
            $problems[] = 'l\'accroche ne reprend rien de l\'extrait du site';
        }

        return $problems;
    }

    /**
     * Suffixes under which each name belongs to someone else, so the registrable domain is one label more:
     *  - shared hosting: on x.github.io or x.alwaysdata.net, anybody can open a site next to the company's one,
     *    so "github.io" says nothing about who wrote the page;
     *  - country suffixes in two levels (acme.co.uk, acme.com.au): "co.uk" is not a company.
     * A short list rather than the whole Public Suffix List (a dependency and a file to keep up to date): the
     * companies come from the French register, the list covers the hosts their sites are usually found on. A host
     * missing from it falls back to the last two labels: add it here when a company's site turns up on it.
     */
    public const SHARED_SUFFIXES = [
        // shared hosting and site builders (each customer gets a sub-domain)
        'alwaysdata.net', 'github.io', 'gitlab.io', 'netlify.app', 'vercel.app', 'pages.dev', 'web.app',
        'firebaseapp.com', 'herokuapp.com', 'onrender.com', 'fly.dev', 'azurewebsites.net', 'webflow.io',
        'wixsite.com', 'wordpress.com', 'blogspot.com', 'myshopify.com', 'jimdofree.com', 'jimdosite.com',
        'e-monsite.com', 'over-blog.com', 'webnode.fr', 'business.site',
        // country suffixes in two levels
        'co.uk', 'org.uk', 'me.uk', 'ltd.uk', 'plc.uk', 'ac.uk', 'gov.uk',
        'com.au', 'net.au', 'org.au', 'co.nz', 'co.za', 'co.jp', 'co.kr', 'co.in',
        'com.br', 'com.cn', 'com.mx', 'com.tr', 'com.sg', 'com.hk', 'com.ar',
        'asso.fr', 'com.fr', 'gouv.fr', 'nom.fr', 'tm.fr',
    ];

    public function sameSite(string $url, string $website): bool
    {
        $domain = self::registrableDomain($url);

        return $domain !== '' && $domain === self::registrableDomain($website);
    }

    /**
     * The part of the host a company owns: one label under the longest known suffix (SHARED_SUFFIXES), or under the
     * last label. kiwo.test, www.kiwo.test and blog.kiwo.test give kiwo.test; kiwo.github.io gives kiwo.github.io;
     * a bare suffix (github.io, co.uk) or a host without a dot belongs to nobody and gives ''.
     */
    public static function registrableDomain(string $url): string
    {
        $host = strtolower(rtrim((string) parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST), '.'));
        if ($host === '') {
            return '';
        }
        // an IP address has no owner above it: the whole address is compared
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            return $host;
        }

        $labels = explode('.', $host);
        $suffixLabels = 1;
        foreach (self::SHARED_SUFFIXES as $suffix) {
            if (str_ends_with('.'.$host, '.'.$suffix)) {
                $suffixLabels = max($suffixLabels, substr_count($suffix, '.') + 1);
            }
        }
        if (count($labels) <= $suffixLabels) {
            return '';
        }

        return implode('.', array_slice($labels, -($suffixLabels + 1)));
    }
}
