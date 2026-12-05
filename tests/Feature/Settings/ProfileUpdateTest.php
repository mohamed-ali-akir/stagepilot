<?php

namespace Tests\Feature\Settings;

use App\Livewire\Settings\Profile;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $this->actingAs($user = User::factory()->create());

        $this->get('/settings/profile')->assertOk();
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = Livewire::test(Profile::class)
            ->set('name', 'Test User')
            ->set('email', 'test@example.com')
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();

        $user->refresh();

        $this->assertEquals('Test User', $user->name);
        $this->assertEquals('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = Livewire::test(Profile::class)
            ->set('name', 'Test User')
            ->set('email', $user->email)
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_changing_the_email_address_removes_the_gmail_app_password_of_the_old_one(): void
    {
        $user = User::factory()->create(['gmail_app_password' => 'abcdabcdabcdabcd']);

        $this->actingAs($user);

        Livewire::test(Profile::class)
            ->set('email', 'nouvelle.adresse@example.com')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $user->refresh();
        $this->assertNull($user->gmail_app_password);
        $this->assertFalse($user->canSendEmails());
    }

    public function test_the_email_address_is_stored_in_lower_case(): void
    {
        $user = User::factory()->create(['email' => 'prenom.nom@example.com', 'gmail_app_password' => 'abcdabcdabcdabcd']);

        $this->actingAs($user);

        Livewire::test(Profile::class)
            ->set('email', ' Prenom.Nom@Example.COM ')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $user->refresh();
        $this->assertSame('prenom.nom@example.com', $user->email);
        // the same address: still verified, the app password still belongs to it
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('abcdabcdabcdabcd', $user->gmail_app_password);
    }

    public function test_an_address_saved_with_capitals_keeps_its_verification_when_only_the_name_changes(): void
    {
        // saved as typed, before addresses were put in lower case
        $user = User::factory()->create(['email' => 'Prenom.Nom@Ecole.fr', 'gmail_app_password' => 'abcdabcdabcdabcd']);

        $this->actingAs($user);

        Livewire::test(Profile::class)
            ->set('name', 'Nouveau Nom')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $user->refresh();
        $this->assertSame('Nouveau Nom', $user->name);
        $this->assertSame('prenom.nom@ecole.fr', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('abcdabcdabcdabcd', $user->gmail_app_password);
    }

    public function test_the_address_of_another_account_is_refused_whatever_its_case(): void
    {
        User::factory()->create(['email' => 'deja.pris@example.com']);
        $user = User::factory()->create();

        $this->actingAs($user);

        Livewire::test(Profile::class)
            ->set('email', 'Deja.Pris@example.com')
            ->call('updateProfileInformation')
            ->assertHasErrors('email');
    }

    public function test_the_gmail_app_password_is_kept_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create(['gmail_app_password' => 'abcdabcdabcdabcd']);

        $this->actingAs($user);

        Livewire::test(Profile::class)
            ->set('name', 'Autre Nom')
            ->set('email', $user->email)
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $this->assertSame('abcdabcdabcdabcd', $user->refresh()->gmail_app_password);
    }

    public function test_user_can_delete_their_account(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = Livewire::test('settings.delete-user-form')
            ->set('password', 'password')
            ->call('deleteUser');

        $response
            ->assertHasNoErrors()
            ->assertRedirect('/');

        $this->assertNull($user->fresh());
        $this->assertFalse(auth()->check());
    }

    public function test_correct_password_must_be_provided_to_delete_account(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = Livewire::test('settings.delete-user-form')
            ->set('password', 'wrong-password')
            ->call('deleteUser');

        $response->assertHasErrors(['password']);

        $this->assertNotNull($user->fresh());
    }

    public function test_the_verification_link_is_sent_again_3_times_in_10_minutes_at_most(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        $this->actingAs($user);

        $component = Livewire::test(Profile::class);
        foreach (range(1, 5) as $click) {
            $component->call('resendVerificationNotification');
        }

        Notification::assertSentToTimes($user, VerifyEmail::class, 3);
    }
}
