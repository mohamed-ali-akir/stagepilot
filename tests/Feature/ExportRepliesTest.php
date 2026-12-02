<?php

use App\Enums\ApplicationStatus;
use App\Enums\ReplyCategory;
use App\Enums\ReplyType;
use App\Models\Company;
use App\Models\JobApplication;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

// The texts of the replies, exported for the ML module (JSON Lines). Names and companies are made up.

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/stagepilot-export-test-'.uniqid();
    $this->output = $this->folder.'/raw/replies.jsonl';
    $this->user = User::factory()->create();
    $this->application = applicationOf($this->user, ApplicationStatus::Interview);
});

afterEach(function () {
    File::deleteDirectory($this->folder);
});

function applicationOf(User $user, ApplicationStatus $status): JobApplication
{
    $company = Company::factory()->create();

    return JobApplication::factory()->sent(3)->for($user)->create(['company_siren' => $company->siren, 'status' => $status]);
}

/** @return list<array<string, mixed>> */
function exportedLines(string $path): array
{
    return array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($path, FILE_IGNORE_NEW_LINES));
}

it('exports one line per reply that has a text, bounces excluded', function () {
    $this->application->replies()->create(['type' => ReplyType::Reply, 'sender' => 'rh@fictive-sarl.test', 'subject' => 'Re: Candidature',
        'body' => 'Êtes-vous disponible mardi à 10 h ?', 'message_id' => '<a@fictive-sarl.test>', 'received_at' => Carbon::parse('2026-10-13 10:00')]);
    $this->application->replies()->create(['type' => ReplyType::AutoReply, 'sender' => 'rh@fictive-sarl.test', 'subject' => 'Absence',
        'body' => '', 'message_id' => '<b@fictive-sarl.test>', 'received_at' => Carbon::parse('2026-10-12 08:00')]);
    $this->application->replies()->create(['type' => ReplyType::Bounce, 'sender' => 'mailer-daemon@googlemail.com', 'subject' => 'Failure',
        'body' => 'Adresse introuvable', 'message_id' => '<c@google.com>', 'received_at' => now()]);
    $this->application->replies()->create(['type' => ReplyType::Reply, 'sender' => 'rh@fictive-sarl.test', 'subject' => 'Ancienne réponse',
        'message_id' => '<d@fictive-sarl.test>', 'received_at' => now()]);

    $this->application->replies()->create(['type' => ReplyType::AutoReply, 'sender' => 'rh@fictive-sarl.test', 'subject' => 'Bien reçu',
        'body' => 'Nous avons bien reçu votre candidature.', 'message_id' => '<e@fictive-sarl.test>', 'received_at' => Carbon::parse('2026-10-14 08:00')]);

    $this->artisan('ml:export-replies', ['--output' => $this->output])
        ->expectsOutputToContain('2 réponse(s) exportée(s)')
        ->assertSuccessful();

    $lines = exportedLines($this->output);
    // the empty text (too big or entirely quoted) is left out: there is nothing to learn from it
    expect($lines)->toHaveCount(2)
        ->and($lines[0])->toBe([
            'id' => $lines[0]['id'],
            'subject' => 'Re: Candidature',
            'body' => 'Êtes-vous disponible mardi à 10 h ?',
            'date' => '2026-10-13T10:00:00+02:00',
            'rule_type' => 'reply',
            'application_status' => 'interview',
            'predicted_label' => null,
            'predicted_probability' => null,
            'model_version' => null,
            'corrected_label' => null,
        ])
        ->and($lines[1]['rule_type'])->toBe('auto_reply')
        ->and($lines[1]['body'])->toBe('Nous avons bien reçu votre candidature.')
        ->and(array_column($lines, 'body'))->not->toContain('');
});

it('fails without leaving a file when the target cannot be replaced', function () {
    $this->application->replies()->create(['type' => ReplyType::Reply, 'sender' => 'rh@fictive-sarl.test', 'subject' => 'Re: Candidature',
        'body' => 'Merci, nous revenons vers vous.', 'message_id' => '<f@fictive-sarl.test>', 'received_at' => now()]);
    File::ensureDirectoryExists($this->output); // a folder where the file should go: rename() cannot replace it

    $this->artisan('ml:export-replies', ['--output' => $this->output])
        ->expectsOutputToContain('Export interrompu')
        ->assertFailed();

    expect(File::exists($this->output.'.tmp'))->toBeFalse();
});

it('writes accents as they are, in UTF-8', function () {
    $this->application->replies()->create(['type' => ReplyType::Reply, 'sender' => 'rh@fictive-sarl.test', 'subject' => 'Réponse',
        'body' => 'Désolés, le poste est déjà pourvu.', 'received_at' => now()]);

    $this->artisan('ml:export-replies', ['--output' => $this->output])->assertSuccessful();

    expect(File::get($this->output))->toContain('Désolés, le poste est déjà pourvu.')->not->toContain(trim((string) json_encode('é'), '"'));
});

it('exports the replies of one student only', function () {
    $other = applicationOf(User::factory()->create(), ApplicationStatus::Negative);
    $other->replies()->create(['type' => ReplyType::Reply, 'sender' => 'rh@autre-sas.test', 'body' => 'Non merci.', 'received_at' => now()]);
    $this->application->replies()->create(['type' => ReplyType::Reply, 'sender' => 'rh@fictive-sarl.test', 'body' => 'Oui, venez mardi.', 'received_at' => now()]);

    $this->artisan('ml:export-replies', ['--output' => $this->output, '--user' => $this->user->id])->assertSuccessful();

    expect(array_column(exportedLines($this->output), 'body'))->toBe(['Oui, venez mardi.']);
});

it('refuses an unknown student', function () {
    $this->artisan('ml:export-replies', ['--output' => $this->output, '--user' => 'abc'])->assertFailed();
    $this->artisan('ml:export-replies', ['--output' => $this->output, '--user' => 999999])->assertFailed();

    expect(File::exists($this->output))->toBeFalse();
});

it('creates the folder and writes an empty file when there is nothing to export', function () {
    expect(File::isDirectory(dirname($this->output)))->toBeFalse();

    $this->artisan('ml:export-replies', ['--output' => $this->output])
        ->expectsOutputToContain('0 réponse(s) exportée(s)')
        ->assertSuccessful();

    expect(File::get($this->output))->toBe('')
        ->and(File::exists($this->output.'.tmp'))->toBeFalse();
});

it('exports the prediction and the student\'s correction, to retrain the model', function () {
    $this->application->replies()->create(['type' => ReplyType::Reply, 'sender' => 'rh@fictive-sarl.test', 'subject' => 'Re: Candidature',
        'body' => 'Nous avons bien reçu votre candidature, mais le poste est pourvu.', 'received_at' => now(),
        'predicted_label' => ReplyCategory::AutoReply, 'predicted_probability' => 0.41, 'model_version' => 'tfidf-test-1', 'predicted_at' => now(),
        'corrected_label' => ReplyCategory::Refusal, 'corrected_at' => now()]);

    $this->artisan('ml:export-replies', ['--output' => $this->output])->assertSuccessful();

    expect(exportedLines($this->output)[0])->toMatchArray([
        'predicted_label' => 'auto_reply',
        'predicted_probability' => 0.41,
        'model_version' => 'tfidf-test-1',
        'corrected_label' => 'refus',
    ]);
});
