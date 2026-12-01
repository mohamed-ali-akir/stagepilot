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
