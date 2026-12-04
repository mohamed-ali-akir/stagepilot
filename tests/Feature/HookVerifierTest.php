<?php

use App\Models\Company;
use App\Services\Hooks\HookVerifier;
use App\Services\Web\PageFetcher;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->company = Company::factory()->create(['name' => 'Kiwo', 'website' => 'https://kiwo.test/']);
    Http::fake([
        'kiwo.test/logiciels*' => Http::response('<html><body><h1>Logiciels</h1><p>Nos logiciels sont développés en interne pour les EHPAD et les SSIAD, de la facturation au dossier de soins.</p></body></html>'),
        '*' => Http::response('', 404),
    ]);
    $this->hook = 'Vos logiciels pour les EHPAD et les SSIAD m\'intéressent, car j\'aimerais travailler sur des applications de gestion utilisées au quotidien.';
});

it('accepts a hook whose excerpt is really on the company site', function () {
    $problems = app(HookVerifier::class)->check($this->company, $this->hook, 'développés en interne pour les EHPAD et les SSIAD', 'https://kiwo.test/logiciels');

    expect($problems)->toBe([]);
});

it('rejects an invented excerpt', function () {
    $problems = app(HookVerifier::class)->check($this->company, $this->hook, 'leader européen des logiciels pour hôpitaux et cliniques', 'https://kiwo.test/logiciels');

    expect(implode(' ', $problems))->toContain('inventée');
});

it('rejects a proof taken from another website', function () {
    $problems = app(HookVerifier::class)->check($this->company, $this->hook, 'développés en interne pour les EHPAD et les SSIAD', 'https://autre-site.test/');

    expect(implode(' ', $problems))->toContain('site de l\'entreprise');
});

it('rejects a hook without proof', function () {
    $problems = app(HookVerifier::class)->check($this->company, $this->hook, '', 'https://kiwo.test/logiciels');

    expect(implode(' ', $problems))->toContain('preuve obligatoire');
});

it('rejects a hook unrelated to its excerpt', function () {
    $offTopic = 'Vos projets de jeux vidéo en réalité virtuelle m\'intéressent, car j\'aimerais découvrir le métier de développeur dans un studio.';
    $problems = app(HookVerifier::class)->check($this->company, $offTopic, 'développés en interne pour les EHPAD et les SSIAD', 'https://kiwo.test/logiciels');

    expect(implode(' ', $problems))->toContain('ne reprend rien');
});

it('rejects a proof address too long to be kept with the hook', function () {
    $problems = app(HookVerifier::class)->check($this->company, $this->hook, 'développés en interne pour les EHPAD et les SSIAD', 'https://kiwo.test/logiciels?'.str_repeat('a', 250));

    expect(implode(' ', $problems))->toContain('trop longue');
});

// The proof address is shown as a link on the review page: whatever the page says, a "javascript:" address
// (whose host can look like the company's site) must never be kept.
it('rejects a proof address that is not a web address', function (string $url) {
    // a fetcher that finds the excerpt whatever the address: only the address itself can be refused
    app()->instance(PageFetcher::class, new class extends PageFetcher
    {
        public function fetch(string $url): array
        {
            return ['url' => $url, 'html' => '<p>Nos logiciels sont développés en interne pour les EHPAD et les SSIAD.</p>'];
        }
    });

    $problems = app(HookVerifier::class)->check($this->company, $this->hook, 'développés en interne pour les EHPAD et les SSIAD', $url);

    expect(implode(' ', $problems))->toContain('http ou https');
})->with([
    'javascript' => ['javascript://kiwo.test/%0aalert(document.cookie)'],
    'no scheme' => ['kiwo.test/logiciels'],
]);

// On a shared host, the site next door belongs to another customer: its pages cannot prove anything about the
// company. Only the address is compared here, no page is fetched.
it('rejects a proof taken from another customer of the same shared host', function (string $website, string $url) {
    expect(app(HookVerifier::class)->sameSite($url, $website))->toBeFalse();
})->with([
    'github.io' => ['https://kiwo.github.io/', 'https://pirate.github.io/kiwo'],
    'alwaysdata.net' => ['kiwo.alwaysdata.net', 'https://autre-client.alwaysdata.net/'],
    'co.uk' => ['https://www.kiwo.co.uk/', 'https://pirate.co.uk/'],
    'com.au' => ['https://kiwo.com.au', 'https://www.autre.com.au/'],
    'the shared host itself' => ['https://github.io/', 'https://github.io/'],
    'no host' => ['https://kiwo.test/', 'https:///logiciels'],
    'a host without a dot' => ['http://localhost/', 'http://localhost/logiciels'],
]);

it('accepts every page of the company\'s own domain', function (string $website, string $url) {
    expect(app(HookVerifier::class)->sameSite($url, $website))->toBeTrue();
})->with([
    'www and a sub-domain' => ['https://www.kiwo.test/', 'https://blog.kiwo.test/article'],
    'no scheme in the website' => ['kiwo.test', 'https://www.kiwo.test/logiciels'],
    'upper case and final dot' => ['https://KIWO.test./', 'https://kiwo.test/'],
    'its own shared sub-domain' => ['https://kiwo.github.io/', 'https://kiwo.github.io/equipe'],
    'two-level suffix' => ['https://www.kiwo.co.uk/', 'https://shop.kiwo.co.uk/'],
    'a .fr domain' => ['https://www.kiwo.fr/', 'https://kiwo.fr/contact'],
    'same IP address' => ['http://192.0.2.10/', 'http://192.0.2.10/page'],
]);

it('keeps the owned part of the host', function () {
    expect(HookVerifier::registrableDomain('https://a.b.kiwo.alwaysdata.net/x'))->toBe('kiwo.alwaysdata.net')
        ->and(HookVerifier::registrableDomain('https://www.kiwo.test/'))->toBe('kiwo.test')
        ->and(HookVerifier::registrableDomain('co.uk'))->toBe('')
        ->and(HookVerifier::registrableDomain('http://192.0.2.10/'))->toBe('192.0.2.10');
});

it('rejects a hook whose proof is on another customer\'s site of the same shared host', function () {
    $this->company->update(['website' => 'https://kiwo.github.io/']);
    // the excerpt is really on the page: only the address can refuse it
    app()->instance(PageFetcher::class, new class extends PageFetcher
    {
        public function fetch(string $url): array
        {
            return ['url' => $url, 'html' => '<p>Nos logiciels sont développés en interne pour les EHPAD et les SSIAD.</p>'];
        }
    });

    $problems = app(HookVerifier::class)->check($this->company, $this->hook, 'développés en interne pour les EHPAD et les SSIAD', 'https://pirate.github.io/');

    expect(implode(' ', $problems))->toContain('site de l\'entreprise');
});
