<?php

use App\Models\Company;
use App\Models\JobApplication;
use App\Models\Program;
use App\Services\EmailComposer;
use Database\Seeders\ReferenceDataSeeder;

beforeEach(function () {
    $this->seed(ReferenceDataSeeder::class);
    $this->sisr = student(['program_id' => Program::where('name', 'BTS SIO option SISR')->value('id')]);
    $this->hospital = Company::factory()->create(['name' => 'Hôpital de Chalon', 'naf_code' => '86.10Z']);
});

it('addresses the emails of a SISR student to the IT department of an organization outside IT', function () {
    $application = JobApplication::factory()->sent()->for($this->sisr)->create(['company_siren' => $this->hospital->siren]);

    $email = app(EmailComposer::class)->application($this->sisr, $application);
    $followUp = app(EmailComposer::class)->followUp($this->sisr, $application);

    expect($email['body'])->toStartWith("À l'attention du service informatique,\n\nBonjour,\n\nJe suis étudiant en BTS SIO option SISR")
        ->toContain("au service de l'équipe qui gère votre informatique (postes, réseau, serveurs)")
        ->not->toContain('vos projets')
        ->and($followUp['body'])->toStartWith("À l'attention du service informatique,\n\nBonjour,\n\nJe me permets");
});

it('keeps the usual email for a company of the SISR activities', function () {
    $company = Company::factory()->create(['naf_code' => '62.03Z']);
    $application = JobApplication::factory()->ready()->for($this->sisr)->create(['company_siren' => $company->siren]);

    expect(app(EmailComposer::class)->application($this->sisr, $application)['body'])
        ->toStartWith("Bonjour,\n\nJe suis étudiant")->toContain('au service de vos projets');
});

it('keeps the usual email for a SLAM student, who never targets IT departments', function () {
    $slam = student();
    $application = JobApplication::factory()->ready()->for($slam)->create(['company_siren' => $this->hospital->siren]);

    expect(app(EmailComposer::class)->application($slam, $application)['body'])->toStartWith("Bonjour,\n\nJe suis étudiant");
});
