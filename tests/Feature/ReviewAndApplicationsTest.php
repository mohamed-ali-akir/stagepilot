<?php

use App\Enums\ApplicationStatus;
use App\Livewire\Applications;
use App\Livewire\Review;
use App\Models\JobApplication;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = student();
    $this->hook = 'Vos logiciels de gestion m\'intéressent, car j\'ai contribué pendant mon stage à la migration d\'une application métier vers Laravel.';
});

it('lists hooks to review and approves one', function () {
    $application = JobApplication::factory()->for($this->user)->create(['hook' => $this->hook, 'hook_generated' => true, 'proof_excerpt' => 'logiciels de gestion pour les PME', 'proof_url' => 'https://x.fr']);

    Livewire::actingAs($this->user)->test(Review::class)
        ->assertSee($application->company->name)
        ->assertSee('logiciels de gestion pour les PME')
        ->call('approve', $application->id)
        ->assertHasNoErrors();

    $application->refresh();
    expect($application->status)->toBe(ApplicationStatus::Ready)
        ->and($application->approved_at)->not->toBeNull()
        ->and($application->hook_generated)->toBeTrue();
});

it('refuses to approve the hook of a company set to « do not contact » in the meantime', function () {
    $application = JobApplication::factory()->for($this->user)->create(['hook' => $this->hook]);
    $application->company->update(['blocked' => true]);

    Livewire::actingAs($this->user)->test(Review::class)
        ->call('approve', $application->id)
        ->assertHasErrors("drafts.{$application->id}");

    expect($application->refresh()->status)->toBe(ApplicationStatus::PendingReview)
        ->and($application->approved_at)->toBeNull();
});

it('refuses an edited hook that breaks the rules', function () {
    $application = JobApplication::factory()->for($this->user)->create(['hook' => $this->hook]);

    Livewire::actingAs($this->user)->test(Review::class)
        ->call('edit', $application->id)
        ->set("drafts.{$application->id}", 'Vous êtes le leader du marché !')
        ->call('approve', $application->id)
        ->assertHasErrors("drafts.{$application->id}");

    expect($application->refresh()->status)->toBe(ApplicationStatus::PendingReview);
});

it('lets the student write a hook when the automatic one failed', function () {
    $application = JobApplication::factory()->for($this->user)->create(['hook_error' => 'extrait introuvable']);

    Livewire::actingAs($this->user)->test(Review::class)
        ->set("drafts.{$application->id}", $this->hook)
        ->call('approve', $application->id);

    expect($application->refresh()->hook)->toBe($this->hook)
        ->and($application->hook_generated)->toBeFalse()
        ->and($application->status)->toBe(ApplicationStatus::Ready);
});

it('discards an application', function () {
    $application = JobApplication::factory()->for($this->user)->create(['hook' => $this->hook]);

    Livewire::actingAs($this->user)->test(Review::class)->call('discard', $application->id);

    expect($application->refresh()->status)->toBe(ApplicationStatus::Ignored);
});

it('never brings back an application that is no longer waiting for review', function (string $action) {
    $sent = JobApplication::factory()->sent()->for($this->user)->create(['hook' => $this->hook]);

    Livewire::actingAs($this->user)->test(Review::class)
        ->call($action, $sent->id)
        ->assertStatus(404);

    expect($sent->refresh()->status)->toBe(ApplicationStatus::Sent);
})->with(['approve', 'discard']);

it('never shows or touches another student\'s applications', function () {
    $other = JobApplication::factory()->for(student())->create(['hook' => $this->hook]);

    Livewire::actingAs($this->user)->test(Review::class)
        ->assertDontSee($other->company->name)
        ->call('approve', $other->id)
        ->assertStatus(404);

    expect($other->refresh()->status)->toBe(ApplicationStatus::PendingReview);
});

it('filters applications and sets a status after a reply', function () {
    $sent = JobApplication::factory()->sent()->for($this->user)->create();
    $ready = JobApplication::factory()->ready()->for($this->user)->create();

    Livewire::actingAs($this->user)->test(Applications::class)
        ->set('status', 'sent')
        ->assertSee($sent->company->name)
        ->assertDontSee($ready->company->name)
        ->call('setStatus', $sent->id, 'interview');

    expect($sent->refresh()->status)->toBe(ApplicationStatus::Interview);
});

it('searches with at most the first 100 characters, like the API', function () {
    $acme = JobApplication::factory()->sent()->for($this->user)->create();
    $acme->company->update(['name' => 'Acme '.str_repeat('a', 95)]);
    $patterns = [];
    DB::listen(function ($query) use (&$patterns) {
        foreach ($query->bindings as $binding) {
            if (is_string($binding) && str_starts_with($binding, '%')) {
                $patterns[] = $binding;
            }
        }
    });

    Livewire::actingAs($this->user)->test(Applications::class)
        ->set('search', 'Acme '.str_repeat('a', 5000))
        ->assertSee('Acme');

    expect($patterns)->not->toBeEmpty()
        ->and(max(array_map('mb_strlen', $patterns)))->toBe(102);
});

it('blocks the company for everyone once a second student chooses "do not contact"', function () {
    $sent = JobApplication::factory()->sent()->for($this->user)->create();
    JobApplication::factory()->for(student())->create(['company_siren' => $sent->company_siren, 'status' => ApplicationStatus::DoNotContact]);

    Livewire::actingAs($this->user)->test(Applications::class)->call('setStatus', $sent->id, 'do_not_contact');

    expect($sent->company->refresh()->blocked)->toBeTrue();
});

it('stops only the student\'s own emails when they alone choose "do not contact"', function () {
    $sent = JobApplication::factory()->sent()->for($this->user)->create();

    Livewire::actingAs($this->user)->test(Applications::class)->call('setStatus', $sent->id, 'do_not_contact');

    expect($sent->company->refresh()->blocked)->toBeFalse()
        ->and($sent->refresh()->status)->toBe(ApplicationStatus::DoNotContact);
});

it('refuses statuses the student cannot set by hand', function () {
    $sent = JobApplication::factory()->sent()->for($this->user)->create();

    Livewire::actingAs($this->user)->test(Applications::class)
        ->call('setStatus', $sent->id, 'ready')
        ->assertHasErrors('value');

    expect($sent->refresh()->status)->toBe(ApplicationStatus::Sent);
});

it('shows the reason a hook could not be written without escaping it twice', function () {
    JobApplication::factory()->for($this->user)->create(['hook_error' => "aucune phrase du site exploitable : écris l'accroche toi-même"]);

    $this->actingAs($this->user)->get(route('review'))
        ->assertSee("écris l'accroche toi-même")
        ->assertDontSee('&amp;#039;', false);
});
