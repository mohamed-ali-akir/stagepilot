<?php

use App\Enums\ApplicationStatus;
use App\Models\Company;
use App\Models\Program;
use App\Services\CompanySearch;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(ReferenceDataSeeder::class);
    $this->user = student();
    $establishment = fn (string $naf, float $lat, float $lon, string $headcount = '12', string $state = 'A') => [
        'activite_principale' => $naf, 'tranche_effectif_salarie' => $headcount, 'etat_administratif' => $state,
        'adresse' => '1 RUE DE LA PAIX 71100 CHALON-SUR-SAONE', 'code_postal' => '71100', 'libelle_commune' => 'CHALON-SUR-SAONE',
        'latitude' => (string) $lat, 'longitude' => (string) $lon,
    ];
    Http::fake([
        'recherche-entreprises.api.gouv.fr/*' => Http::response([
            'total_pages' => 1,
            'results' => [
                ['siren' => '111111111', 'nom_complet' => 'ACME LOGICIELS', 'nature_juridique' => '5710', 'matching_etablissements' => [$establishment('62.01Z', 46.79, 4.86)]],
                ['siren' => '222222222', 'nom_complet' => 'JEAN DUPONT', 'nature_juridique' => '1000', 'matching_etablissements' => [$establishment('62.01Z', 46.79, 4.86)]],
                ['siren' => '333333333', 'nom_complet' => 'TROP LOIN', 'nature_juridique' => '5710', 'matching_etablissements' => [$establishment('62.01Z', 48.85, 2.35)]],
                ['siren' => '444444444', 'nom_complet' => 'FERMEE', 'nature_juridique' => '5710', 'matching_etablissements' => [$establishment('62.01Z', 46.79, 4.86, '12', 'F')]],
                ['siren' => '555555555', 'nom_complet' => 'DEPANNAGE PC', 'nature_juridique' => '5499', 'matching_etablissements' => [$establishment('95.11Z', 46.80, 4.85, 'NN')]],
            ],
        ]),
    ]);
});

it('adds nearby open companies and creates applications to review', function () {
    $created = app(CompanySearch::class)->searchFor($this->user);

    expect($created)->toBe(2)
        ->and(Company::pluck('siren')->sort()->values()->all())->toBe(['111111111', '555555555']);
    $acme = $this->user->jobApplications()->where('company_siren', '111111111')->first();
    expect($acme->status)->toBe(ApplicationStatus::PendingReview)
        ->and($acme->priority)->toBe('A')
        ->and($acme->distance_km)->toBeLessThan(5)
        ->and(Company::find('111111111')->name)->toBe('Acme Logiciels');
});

it('gives a lower priority to repair shops with unknown headcount', function () {
    app(CompanySearch::class)->searchFor($this->user);

    expect($this->user->jobApplications()->where('company_siren', '555555555')->value('priority'))->toBe('C');
});

it('never creates the same application twice', function () {
    app(CompanySearch::class)->searchFor($this->user);

    expect(app(CompanySearch::class)->searchFor($this->user))->toBe(0)
        ->and($this->user->jobApplications()->count())->toBe(2);
});

it('keeps the data found outside within their columns', function () {
    $company = Company::factory()->create([
        'name' => str_repeat('Acme ', 60),
        'address' => str_repeat('1 rue de la Paix ', 20),
        'email' => str_repeat('a', 250).'@kiwo.test',
        'website' => 'https://kiwo.test/'.str_repeat('a', 250),
    ])->fresh();

    expect(mb_strlen($company->name))->toBe(255)
        ->and(mb_strlen($company->address))->toBe(255)
        ->and($company->email)->toBeNull('an address cut in the middle would be wrong')
        ->and($company->website)->toBeNull();
});

it('keeps a company name longer than its column, cut to 255 characters, without stopping the search', function () {
    Http::swap(new Factory);
    Http::fake(['recherche-entreprises.api.gouv.fr/*' => Http::response([
        'total_pages' => 1,
        'results' => [
            ['siren' => '666666666', 'nom_complet' => str_repeat('GROUPE ACME ', 30), 'nature_juridique' => '5710',
                'matching_etablissements' => [['activite_principale' => '62.01Z', 'tranche_effectif_salarie' => '12',
                    'adresse' => str_repeat('1 RUE DE LA PAIX ', 20), 'latitude' => '46.79', 'longitude' => '4.86']]],
            ['siren' => '777777777', 'nom_complet' => 'APRES', 'nature_juridique' => '5710',
                'matching_etablissements' => [['activite_principale' => '62.01Z', 'latitude' => '46.79', 'longitude' => '4.86']]],
        ],
    ])]);

    expect(app(CompanySearch::class)->searchFor($this->user))->toBe(2)
        ->and(mb_strlen(Company::find('666666666')->name))->toBe(255)
        ->and(mb_strlen(Company::find('666666666')->address))->toBe(255);
});

it('skips companies that asked not to be contacted', function () {
    Company::factory()->create(['siren' => '111111111', 'blocked' => true]);

    app(CompanySearch::class)->searchFor($this->user);

    expect($this->user->jobApplications()->where('company_siren', '111111111')->exists())->toBeFalse();
});

it('declares every activity code a program targets', function () {
    foreach (ReferenceDataSeeder::PROGRAMS as $name => $codes) {
        expect(array_values(array_diff(array_keys($codes), array_keys(ReferenceDataSeeder::NAF_CODES))))->toBe([], $name)
            ->and(Program::where('name', $name)->firstOrFail()->nafCodes()->count())->toBe(count($codes), $name);
    }
});

it('searches the infrastructure and network companies for a SISR student, ranked for that option', function () {
    $sisr = student(['program_id' => Program::where('name', 'BTS SIO option SISR')->value('id')]);
    // 6 to 9 employees: the priority of the option, neither raised nor lowered by the size
    $establishment = fn (string $naf) => ['activite_principale' => $naf, 'tranche_effectif_salarie' => '03', 'latitude' => '46.79', 'longitude' => '4.86'];
    Http::swap(new Factory);
    Http::fake(['recherche-entreprises.api.gouv.fr/*' => Http::response([
        'total_pages' => 1,
        'results' => [
            ['siren' => '810000001', 'nom_complet' => 'INFOGERANCE', 'nature_juridique' => '5710', 'matching_etablissements' => [$establishment('62.03Z')]],
            ['siren' => '810000002', 'nom_complet' => 'INTEGRATEUR RESEAUX', 'nature_juridique' => '5710', 'matching_etablissements' => [$establishment('46.51Z')]],
            ['siren' => '810000003', 'nom_complet' => 'BOUTIQUE PC', 'nature_juridique' => '5710', 'matching_etablissements' => [$establishment('47.41Z')]],
        ],
    ])]);

    expect(app(CompanySearch::class)->searchFor($sisr))->toBe(3)
        ->and($sisr->jobApplications()->orderBy('company_siren')->pluck('priority')->all())->toBe(['A', 'B', 'C']);
    Http::assertSent(function (Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $codes = explode(',', $query['activite_principale']);

        // telecoms and integrators are asked for, software publishers and web agencies (SLAM) are not
        return array_diff(['61.10Z', '61.20Z', '61.90Z', '46.51Z', '47.41Z', '62.03Z'], $codes) === []
            && array_intersect(['58.29C', '73.11Z', '58.21Z'], $codes) === [];
    });
});
