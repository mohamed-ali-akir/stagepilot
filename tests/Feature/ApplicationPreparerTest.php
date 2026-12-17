<?php

use App\Enums\ApplicationStatus;
use App\Enums\ValidationMode;
use App\Jobs\PrepareApplicationsJob;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\JobApplication;
use App\Models\User;
use App\Services\ApplicationPreparer;
use App\Services\CompanySearch;
use App\Services\Hooks\HookGenerator;
use App\Services\Hooks\HookProposal;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeHookGenerator;

beforeEach(function () {
    $this->user = student();
    $this->company = Company::factory()->create([
        'name' => 'Kiwo', 'website' => 'https://kiwo.test/', 'email' => 'service.client@kiwo.test',
        'website_searched' => true, 'email_searched' => true,
    ]);
    $this->application = JobApplication::factory()->for($this->user)->create(['company_siren' => $this->company->siren]);
    Http::fake([
        'kiwo.test*' => Http::response('<html><body><p>Nos logiciels sont développés en interne pour les EHPAD et les SSIAD, de la facturation au dossier de soins.</p></body></html>'),
        '*' => Http::response('', 404),
    ]);
    $this->hook = 'Vos logiciels pour les EHPAD et les SSIAD m\'intéressent, car j\'aimerais travailler sur des applications de gestion utilisées au quotidien.';
});

it('keeps a verified hook for manual review', function () {
    fakeClaude(FakeHookGenerator::proposal($this->hook, 'développés en interne pour les EHPAD et les SSIAD', 'https://kiwo.test/'));

    expect(app(ApplicationPreparer::class)->prepareOne($this->user, $this->application))->toBe('prepared');
    $this->application->refresh();
    expect($this->application->status)->toBe(ApplicationStatus::PendingReview)
        ->and($this->application->hook)->toBe($this->hook)
        ->and($this->application->proof_url)->toBe('https://kiwo.test/')
        ->and($this->application->approved_at)->toBeNull();
});

it('keeps a hook written by Claude for review even in automatic mode (the site could steer the AI)', function () {
    $this->user->profile->update(['validation_mode' => ValidationMode::AutoWithVeto]);
    fakeClaude(FakeHookGenerator::proposal($this->hook, 'développés en interne pour les EHPAD et les SSIAD', 'https://kiwo.test/'));

    app(ApplicationPreparer::class)->prepareOne($this->user->fresh('profile'), $this->application);

    expect($this->application->refresh()->status)->toBe(ApplicationStatus::PendingReview)
        ->and($this->application->hook)->toBe($this->hook);
});

it('refuses a hook whose proof is not on the site', function () {
    fakeClaude(FakeHookGenerator::proposal($this->hook, 'leader européen des logiciels pour les hôpitaux', 'https://kiwo.test/'));

    expect(app(ApplicationPreparer::class)->prepareOne($this->user, $this->application))->toBe('failed');
    $this->application->refresh();
    expect($this->application->hook)->toBeNull()
        ->and($this->application->hook_error)->toContain('inventée');
});

it('discards companies Claude finds unrelated', function () {
    fakeClaude(FakeHookGenerator::proposal('', '', '', relevant: false, reason: 'imprimerie, pas de numérique'));

    expect(app(ApplicationPreparer::class)->prepareOne($this->user, $this->application))->toBe('ignored');
    expect($this->application->refresh()->status)->toBe(ApplicationStatus::Ignored)
        ->and($this->application->notes)->toContain('imprimerie');
});

it('keeps only the start of a very long reason given by the AI (the site can steer it)', function () {
    fakeClaude(FakeHookGenerator::proposal('', '', '', relevant: false, reason: 'hors numérique '.str_repeat('x', 100_000)));

    app(ApplicationPreparer::class)->prepareOne($this->user, $this->application);

    expect($this->application->refresh()->notes)->toContain('hors sujet : hors numérique')
        ->and(mb_strlen($this->application->notes))->toBeLessThan(300);
});

it('discards companies without email and does not call Claude', function () {
    $this->company->update(['email' => null]);
    $claude = fakeClaude();

    expect(app(ApplicationPreparer::class)->prepareOne($this->user, $this->application->fresh()))->toBe('ignored')
        ->and($claude->calls)->toBe(0)
        ->and($this->application->refresh()->notes)->toContain('à appeler');
});

it('stores the Claude error so the student can write the hook', function () {
    fakeClaude('erreur API Claude : RateLimitError');

    app(ApplicationPreparer::class)->prepareOne($this->user, $this->application);

    expect($this->application->refresh()->hook_error)->toContain('RateLimitError');
});

it('keeps trying companies until it has the number of hooks asked', function () {
    fakeClaude(FakeHookGenerator::proposal($this->hook, 'développés en interne pour les EHPAD et les SSIAD', 'https://kiwo.test/'));
    // three companies without email come first: they are discarded and do not count
    foreach (range(1, 3) as $i) {
        $company = Company::factory()->create(['website' => 'https://kiwo.test/', 'email' => null, 'website_searched' => true, 'email_searched' => true]);
        JobApplication::factory()->for($this->user)->create(['company_siren' => $company->siren, 'priority' => 0]);
    }
    $this->application->update(['priority' => 5]);

    $stats = app(ApplicationPreparer::class)->prepare($this->user, 1);

    expect($stats)->toMatchArray(['prepared' => 1, 'ignored' => 3])
        ->and($this->application->refresh()->hook)->toBe($this->hook);
});

it('stops at the daily limit of hooks', function () {
    config(['stagepilot.prepare_daily_limit' => 2]);
    fakeClaude(FakeHookGenerator::proposal($this->hook, 'développés en interne pour les EHPAD et les SSIAD', 'https://kiwo.test/'));
    foreach (range(1, 3) as $i) {
        $company = Company::factory()->create(['website' => 'https://kiwo.test/', 'email' => "contact{$i}@kiwo.test", 'website_searched' => true, 'email_searched' => true]);
        JobApplication::factory()->for($this->user)->create(['company_siren' => $company->siren]);
    }

    expect(app(ApplicationPreparer::class)->prepare($this->user, 20)['prepared'])->toBe(2)
        ->and(ApplicationPreparer::remainingToday($this->user))->toBe(0)
        ->and(app(ApplicationPreparer::class)->prepare($this->user, 5)['prepared'])->toBe(0);
});

it('stops at the daily limit of calls to the engine, refused hooks included', function () {
    config(['stagepilot.prepare_daily_call_limit' => 3]);
    // the excerpt is not on the site: every hook is refused by the verification, none is written
    fakeClaude(FakeHookGenerator::proposal($this->hook, 'une phrase qui ne figure nulle part sur le site de Kiwo', 'https://kiwo.test/'));
    foreach (range(1, 5) as $i) {
        $company = Company::factory()->create(['website' => 'https://kiwo.test/', 'email' => "contact{$i}@kiwo.test", 'website_searched' => true, 'email_searched' => true]);
        JobApplication::factory()->for($this->user)->create(['company_siren' => $company->siren]);
    }

    $stats = app(ApplicationPreparer::class)->prepare($this->user, 20);

    expect($stats['prepared'])->toBe(0)
        ->and($stats['failed'])->toBe(3)
        ->and(ActivityLog::where('user_id', $this->user->id)->where('action', 'hook_requested')->count())->toBe(3)
        ->and(ApplicationPreparer::remainingToday($this->user))->toBe(0)
        ->and(app(ApplicationPreparer::class)->prepare($this->user, 5)['failed'])->toBe(0);
});

it('gives up after trying the maximum number of companies', function () {
    config(['stagepilot.prepare_max_companies' => 2]);
    $claude = fakeClaude();
    $this->company->update(['email' => null]);
    foreach (range(1, 3) as $i) {
        $company = Company::factory()->create(['website' => 'https://kiwo.test/', 'email' => null, 'website_searched' => true, 'email_searched' => true]);
        JobApplication::factory()->for($this->user)->create(['company_siren' => $company->siren]);
    }

    expect(app(ApplicationPreparer::class)->prepare($this->user, 5))->toMatchArray(['prepared' => 0, 'ignored' => 2])
        ->and($claude->calls)->toBe(0);
});

it('never lets a second worker start a preparation that is still running', function () {
    $timeout = (new ReflectionClass(PrepareApplicationsJob::class))->getProperty('timeout')->getDefaultValue();

    expect(config('queue.connections.database.retry_after'))->toBeGreaterThan($timeout);
});

it('sets aside a company that breaks and goes on with the next one, then writes the journal', function () {
    Exceptions::fake();
    $second = Company::factory()->create(['website' => 'https://kiwo.test/', 'email' => 'rh@kiwo.test', 'website_searched' => true, 'email_searched' => true]);
    $next = JobApplication::factory()->for($this->user)->create(['company_siren' => $second->siren, 'priority' => 5]);
    $this->application->update(['priority' => 0]);
    // the AI engine crashes on the first company only
    app()->instance(HookGenerator::class, new class($this->hook) implements HookGenerator
    {
        public int $calls = 0;

        public function __construct(private string $hook) {}

        public function propose(User $user, Company $company, string $siteText): HookProposal|string
        {
            if (++$this->calls === 1) {
                throw new RuntimeException('réponse illisible');
            }

            return FakeHookGenerator::proposal($this->hook, 'développés en interne pour les EHPAD et les SSIAD', 'https://kiwo.test/');
        }
    });

    $stats = app(ApplicationPreparer::class)->prepare($this->user, 2);

    expect($stats)->toMatchArray(['prepared' => 1, 'failed' => 1])
        ->and($this->application->refresh()->hook_error)->toContain('à reprendre à la main')
        ->and($next->refresh()->hook)->toBe($this->hook)
        ->and(ActivityLog::where('user_id', $this->user->id)->where('action', 'prepare')->value('details'))->toContain('1 à reprendre à la main');
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'réponse illisible');
});

it('still writes the journal when the company search breaks', function () {
    Exceptions::fake();
    fakeClaude();
    $this->company->update(['email' => null]);
    app()->instance(CompanySearch::class, Mockery::mock(CompanySearch::class, fn ($mock) => $mock->shouldReceive('searchFor')->andThrow(new RuntimeException('API publique indisponible'))));

    expect(app(ApplicationPreparer::class)->prepare($this->user, 2))->toMatchArray(['prepared' => 0, 'ignored' => 1])
        ->and(ActivityLog::where('user_id', $this->user->id)->where('action', 'prepare')->exists())->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'API publique indisponible');
});
