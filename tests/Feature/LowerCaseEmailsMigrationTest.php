<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

function lowerCaseEmailsMigration(): object
{
    return require database_path('migrations/2026_12_05_100000_lower_case_user_emails.php');
}

it('puts the addresses saved with capitals in lower case, and keeps their verification', function () {
    $typed = User::factory()->create(['email' => 'Prenom.Nom@Ecole.fr', 'gmail_app_password' => 'abcdabcdabcdabcd']);
    $lower = User::factory()->create(['email' => 'deja.minuscule@example.com']);

    lowerCaseEmailsMigration()->up();

    expect($typed->refresh()->email)->toBe('prenom.nom@ecole.fr')
        ->and($typed->email_verified_at)->not->toBeNull()
        ->and($typed->gmail_app_password)->toBe('abcdabcdabcdabcd')
        ->and($lower->refresh()->email)->toBe('deja.minuscule@example.com');
});

it('stops with a clear message and changes nothing when two accounts only differ by their capitals', function () {
    if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped(
            'MySQL/MariaDB compare the addresses without case (default collation): the unique index on users.email '
            .'already forbids two accounts that only differ by their capitals, so this case cannot exist there.'
        );
    }

    $first = User::factory()->create(['email' => 'meme@example.com']);
    $second = User::factory()->create(['email' => 'Meme@Example.com']);
    $other = User::factory()->create(['email' => 'Autre@Example.com']);

    expect(fn () => lowerCaseEmailsMigration()->up())
        ->toThrow(RuntimeException::class, "meme@example.com ({$first->id}, {$second->id})");

    expect(DB::table('users')->orderBy('id')->pluck('email')->all())
        ->toBe(['meme@example.com', 'Meme@Example.com', 'Autre@Example.com'])
        ->and($other->refresh()->email)->toBe('Autre@Example.com');
});
