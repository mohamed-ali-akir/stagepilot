<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\CreateNewUser;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::registration());
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get(route('register'));

        $response->assertOk();
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post(route('register.store'), [
            'name' => 'John Doe',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertSessionHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticated();
    }

    public function test_the_email_address_is_stored_in_lower_case_at_registration(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Prénom Nom',
            'email' => ' Prenom.Nom@Ecole.fr ',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasNoErrors();

        $this->assertSame('prenom.nom@ecole.fr', auth()->user()->email);
    }

    public function test_the_registration_action_stores_the_address_in_lower_case_even_when_called_directly(): void
    {
        // Fortify lowers the address of the sign-up form (lowercase_usernames): the action must not count on it
        $user = app(CreateNewUser::class)->create([
            'name' => 'Prénom Nom',
            'email' => ' Prenom.Nom@Ecole.fr ',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertSame('prenom.nom@ecole.fr', $user->email);
    }

    public function test_an_address_already_taken_with_other_capitals_is_refused_at_registration(): void
    {
        User::factory()->create(['email' => 'deja.pris@example.com']);

        $this->post(route('register.store'), [
            'name' => 'Autre',
            'email' => 'Deja.Pris@Example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_only_invited_emails_can_register_when_a_list_is_set(): void
    {
        config(['stagepilot.invited_emails' => ['ami@example.com']]);
        $form = ['name' => 'Inconnu', 'password' => 'password', 'password_confirmation' => 'password'];

        $this->post(route('register.store'), $form + ['email' => 'inconnu@example.com'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post(route('register.store'), $form + ['email' => 'Ami@Example.com'])->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }

    public function test_an_invited_address_must_still_be_confirmed_by_its_owner(): void
    {
        Notification::fake();
        config(['stagepilot.invited_emails' => ['ami@example.com']]);

        $this->post(route('register.store'), [
            'name' => 'Ami', 'email' => 'ami@example.com', 'password' => 'password', 'password_confirmation' => 'password',
        ])->assertSessionHasNoErrors();

        $user = User::where('email', 'ami@example.com')->firstOrFail();
        $this->assertFalse($user->hasVerifiedEmail(), 'knowing an invited address must not be enough to own the account');
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));
    }
}
