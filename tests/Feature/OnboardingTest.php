<?php

use App\Livewire\Onboarding;
use App\Models\Program;
use App\Models\User;
use App\Services\Geocoder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(ReferenceDataSeeder::class);
    Storage::fake('local');
    fakeMailbox();
    Http::fake(['api-adresse.data.gouv.fr/*' => Http::response(['features' => [[
        'geometry' => ['coordinates' => [4.8539, 46.7806]],
        'properties' => ['city' => 'Chalon-sur-Saône', 'label' => '1 Place de l\'Hôtel de Ville 71100 Chalon-sur-Saône'],
    ]]])]);
    $this->user = User::factory()->create();
});

function fillQuestionnaire($component, string $program = 'BTS SIO option SLAM')
{
    return $component
        ->set('program_id', Program::where('name', $program)->value('id'))
        ->set('school', 'Lycée Mathias')
        ->set('internship_start', '2027-01-04')
        ->set('internship_end', '2027-02-12')
        ->call('next')
        ->set('address', '1 place de l\'Hôtel de Ville, Chalon')
        ->set('radius_km', 35)
        ->call('next')
        ->set('experiences.0.title', 'Stage développeur web')
        ->set('experiences.0.description', 'Migration d\'une application métier PHP vers Laravel, module par module.')
        ->set('experiences.0.role', 'team')
        ->call('next')
        ->set('skills.0.name', 'Laravel')
        ->set('skills.0.level', 'good')
        ->call('next')
        ->set('phone', '06 39 98 01 02')
        ->set('cv', UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'))
        ->set('gmail_app_password', 'abcd efgh ijkl mnop');
}

it('creates the profile with sending paused', function () {
    fillQuestionnaire(Livewire::actingAs($this->user)->test(Onboarding::class))
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard'));

    $user = $this->user->fresh(['profile', 'experiences', 'skills']);
    expect($user->profile->city)->toBe('Chalon-sur-Saône')
        ->and($user->profile->latitude)->toBe(46.7806)
        ->and($user->profile->paused)->toBeTrue()
        ->and($user->experiences)->toHaveCount(1)
        ->and($user->experiences[0]->role->value)->toBe('team')
        ->and($user->skills->pluck('name')->all())->toBe(['Laravel'])
        ->and($user->gmail_app_password)->toBe('abcdefghijklmnop');
    Storage::disk('local')->assertExists($user->profile->cv_path);
});

it('creates the profile of a SISR student with the SISR option', function () {
    fillQuestionnaire(Livewire::actingAs($this->user)->test(Onboarding::class), 'BTS SIO option SISR')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard'));

    expect($this->user->fresh('profile.program')->profile->program->name)->toBe('BTS SIO option SISR');
});

it('saves only the experience fields of the form, never extra keys sent by the browser', function () {
    fillQuestionnaire(Livewire::actingAs($this->user)->test(Onboarding::class))
        ->set('experiences.0.started_at', 'pas une date')
        ->set('experiences.0.ended_at', '1900-01-01')
        ->call('save')
        ->assertHasNoErrors();

    $experience = DB::table('experiences')->where('user_id', $this->user->id)->sole();
    expect($experience->started_at)->toBeNull()
        ->and($experience->ended_at)->toBeNull()
        ->and($experience->title)->toBe('Stage développeur web');
});

it('stores the Gmail app password encrypted', function () {
    fillQuestionnaire(Livewire::actingAs($this->user)->test(Onboarding::class))->call('save');

    $raw = DB::table('users')->where('id', $this->user->id)->value('gmail_app_password');
    expect($raw)->not->toContain('abcdefghijklmnop');
});

it('validates each step before moving on', function () {
    Livewire::actingAs($this->user)->test(Onboarding::class)
        ->set('internship_start', '2027-02-12')
        ->set('internship_end', '2027-01-04')
        ->call('next')
        ->assertHasErrors(['program_id', 'school', 'internship_end'])
        ->assertSet('step', 1);
});

it('refuses an address that cannot be found', function () {
    $this->mock(Geocoder::class, fn ($mock) => $mock->shouldReceive('locate')->andReturn(null));

    Livewire::actingAs($this->user)->test(Onboarding::class)
        ->set('step', 2)
        ->set('address', 'nulle part')
        ->call('next')
        ->assertHasErrors('address')
        ->assertSet('step', 2);
});

it('takes an answer of the address API without coordinates for an address not found', function (mixed $feature) {
    // a new client: the answer faked in beforeEach would be found first
    Http::swap(new HttpFactory);
    Http::fake(['api-adresse.data.gouv.fr/*' => Http::response(['features' => [$feature]])]);

    expect(app(Geocoder::class)->locate('1 place de l\'Hôtel de Ville, Chalon'))->toBeNull();

    Livewire::actingAs($this->user)->test(Onboarding::class)
        ->set('step', 2)
        ->set('address', '1 place de l\'Hôtel de Ville, Chalon')
        ->call('next')
        ->assertHasErrors('address')
        ->assertSet('step', 2);
})->with([
    'no geometry' => [['properties' => ['city' => 'Chalon-sur-Saône']]],
    'coordinates not a list' => [['geometry' => ['coordinates' => 'x']]],
    'one coordinate only' => [['geometry' => ['coordinates' => [4.8539]]]],
    'not numbers' => [['geometry' => ['coordinates' => ['a', 'b']]]],
    'not an object' => ['texte'],
]);

it('accepts the Gmail app password as Google shows it, with or without its spaces', function (string $password) {
    Livewire::actingAs($this->user)->test(Onboarding::class)
        ->set('gmail_app_password', $password)->call('testGmail')
        ->assertHasNoErrors('gmail_app_password')
        ->assertSet('gmailOk', true);
})->with(['abcd efgh ijkl mnop', 'abcdefghijklmnop']);

it('refuses a Gmail app password that is not 16 letters', function (string $password) {
    Livewire::actingAs($this->user)->test(Onboarding::class)
        ->set('gmail_app_password', $password)->call('testGmail')
        ->assertHasErrors('gmail_app_password');
})->with([
    'too few letters, padded with spaces' => ['a b c d e f g h i'],
    'leading spaces' => ['   abcdefghijklmnop'],
    'spaces in the wrong places' => ['ab cdefghijklmnop'],
    '15 letters' => ['abcdefghijklmno'],
    'digits' => ['abcd efgh ijkl 1234'],
]);

it('limits the address and Gmail checks, which call outside services', function () {
    $this->mock(Geocoder::class, fn ($mock) => $mock->shouldReceive('locate')->times(10)->andReturn(null));
    $component = Livewire::actingAs($this->user)->test(Onboarding::class)->set('step', 2)->set('address', 'nulle part');
    foreach (range(1, 11) as $try) {
        $component->call('next');
    }
    $component->assertSee('Trop d&#039;essais', false);

    $gmail = Livewire::actingAs($this->user)->test(Onboarding::class)->set('gmail_app_password', 'abcdefghijklmnop');
    foreach (range(1, 6) as $try) {
        $gmail->call('testGmail');
    }
    $gmail->assertHasErrors('gmail_app_password');
});

it('tests the Gmail app password', function () {
    Livewire::actingAs($this->user)->test(Onboarding::class)
        ->set('gmail_app_password', 'abcdefghijklmnop')->call('testGmail')->assertSet('gmailOk', true)
        ->set('gmail_app_password', 'zzzzzzzzzzzzzzzz')->call('testGmail')->assertSet('gmailOk', false);
});

it('reloads the profile for editing without asking the CV or password again', function () {
    $user = student(['cv_path' => 'cvs/cv-1.pdf']);

    Livewire::actingAs($user)->test(Onboarding::class)
        ->assertSet('school', $user->profile->school)
        ->assertSet('experiences.0.title', 'Stage développeur web')
        ->set('school', 'Nouveau lycée')
        ->call('save')
        ->assertHasNoErrors();

    expect($user->profile->refresh()->school)->toBe('Nouveau lycée')
        ->and($user->fresh()->gmail_app_password)->toBe('abcdefghijklmnop');
});

it('names the fields in French in the error messages (not "program id")', function () {
    $component = Livewire::actingAs($this->user)->test(Onboarding::class)->call('next');

    expect($component->errors()->first('program_id'))->toContain('formation')->not->toContain('program');
});

it('offers a real empty choice for the program, so no program looks selected by mistake', function () {
    Livewire::actingAs($this->user)->test(Onboarding::class)
        ->assertSeeHtml('value=""')
        ->assertSee('Choisis ta formation');
});

it('shows the confirmation with its apostrophe, not "d&#039;"', function () {
    $this->actingAs(student())->withSession(['status' => "Lance la recherche d'entreprises"])
        ->get(route('dashboard'))
        ->assertSee("Lance la recherche d'entreprises")
        ->assertDontSee('&amp;#039;', false);
});

it('lets the CV upload work with "php artisan serve" on Windows (TEMP is passed to the PHP server)', function () {
    expect(ServeCommand::$passthroughVariables)->toContain('TEMP')->toContain('TMP');
});

it('shows the automatic mode as unavailable with every hook engine (a human reads each hook)', function (string $provider) {
    config(['stagepilot.hook_provider' => $provider]);

    $component = Livewire::actingAs($this->user)->test(Onboarding::class);

    expect($component->instance()->automaticValidationAvailable)->toBeFalse();
    $component->set('step', 5)->assertSee('chaque accroche doit être relue avant l', false);
})->with(['template', 'groq', 'claude']);

it('never takes the position from the browser, only from the address', function (string $property, mixed $value) {
    $component = Livewire::actingAs($this->user)->test(Onboarding::class);

    expect(fn () => $component->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'latitude' => ['latitude', 48.8566],
    'longitude' => ['longitude', 2.3522],
    'city' => ['city', 'Paris'],
]);

it('asks to locate a changed address again before saving, instead of keeping the old position', function () {
    $user = student(['cv_path' => 'cvs/cv-1.pdf']);
    $before = $user->profile->only(['address', 'latitude', 'longitude', 'city']);

    Livewire::actingAs($user)->test(Onboarding::class)
        ->call('goTo', 2)
        ->set('address', '1 place de l\'Hôtel de Ville, Chalon')
        ->call('goTo', 5)
        ->call('save')
        ->assertHasErrors('address')
        ->assertSet('step', 2);

    expect($user->profile->refresh()->only(['address', 'latitude', 'longitude', 'city']))->toBe($before);
});

it('bounds the lists sent to the AI and keeps the links to the web', function (string $property, mixed $value) {
    $user = student(['cv_path' => 'cvs/cv-1.pdf']);
    $component = Livewire::actingAs($user)->test(Onboarding::class);
    if ($property === 'experiences') {
        $value = array_fill(0, 11, $component->get('experiences.0'));
    }

    $component->set($property, $value)->call('save')->assertHasErrors($property);
})->with([
    'eleven experiences' => ['experiences', null],
    'thirty-one skills' => ['skills', array_map(fn ($i) => ['name' => "Outil $i", 'level' => 'good'], range(1, 31))],
    'ftp link' => ['github_url', 'ftp://github.com/moi'],
    'file link' => ['portfolio_url', 'file://serveur/partage'],
]);
