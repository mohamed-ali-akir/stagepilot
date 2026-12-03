<?php

use App\Enums\ApplicationStatus;
use App\Enums\ReplyCategory;
use App\Enums\ReplyType;
use App\Jobs\ClassifyReplyJob;
use App\Livewire\Applications;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\JobApplication;
use App\Models\Reply;
use App\Models\User;
use App\Services\DemoAccount;
use App\Services\Ml\ClassifierException;
use App\Services\Ml\HttpReplyClassifier;
use App\Services\Ml\NullReplyClassifier;
use App\Services\Ml\Prediction;
use App\Services\Ml\ReplyClassifier;
use App\Services\ReplyCorrector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

// Classification of company replies by the ML service (ml/service). Texts and companies are made up.

beforeEach(function () {
    $this->user = student();
    $company = Company::factory()->create(['name' => 'Fictive SARL', 'email' => 'rh@fictive-sarl.test']);
    $this->application = JobApplication::factory()->sent(3)->for($this->user)->create(['company_siren' => $company->siren, 'status' => ApplicationStatus::ReplyReceived]);
});

function mlReply(JobApplication $application, array $attributes = []): Reply
{
    return $application->replies()->create([
        'type' => ReplyType::Reply,
        'sender' => 'rh@fictive-sarl.test',
        'subject' => 'Re: Candidature',
        'body' => 'Seriez-vous disponible mardi pour un appel ?',
        'received_at' => now(),
        ...$attributes,
    ]);
}

function mlPrediction(ReplyCategory $category = ReplyCategory::Interview, float $probability = 0.9): Prediction
{
    return new Prediction($category, $probability, 'tfidf-test-1');
}

describe('the HTTP classifier', function () {
    it('sends the text to /predict and reads the answer', function () {
        Http::fake(['ml.test/predict' => Http::response([
            'label' => 'refus', 'probability' => 0.91,
            'probabilities' => ['entretien' => 0.01, 'positive' => 0.03, 'refus' => 0.91, 'auto_reply' => 0.03, 'autre' => 0.02],
            'model_version' => 'tfidf-2026-12-01',
        ])]);

        $prediction = (new HttpReplyClassifier('https://ml.test/'))->classify("Re: Candidature\nNous ne donnerons pas suite.");

        expect($prediction->category)->toBe(ReplyCategory::Refusal)
            ->and($prediction->probability)->toBe(0.91)
            ->and($prediction->modelVersion)->toBe('tfidf-2026-12-01');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://ml.test/predict'
            && $request->method() === 'POST'
            && $request['text'] === "Re: Candidature\nNous ne donnerons pas suite."
            && ! $request->hasHeader('Authorization'));
    });

    it('sends the token when one is set', function () {
        Http::fake(['ml.test/*' => Http::response(['label' => 'entretien', 'probability' => 1, 'model_version' => 'v1'])]);

        expect((new HttpReplyClassifier('https://ml.test', 'jeton-secret'))->classify('Bonjour')->probability)->toBe(1.0);

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer jeton-secret'));
    });

    it('refuses an answer it does not understand', function (mixed $body, string $message) {
        Http::fake(['ml.test/*' => Http::response($body)]);

        expect(fn () => (new HttpReplyClassifier('https://ml.test'))->classify('Bonjour'))
            ->toThrow(ClassifierException::class, $message);
    })->with([
        'unknown category' => [['label' => 'peut-etre', 'probability' => 0.5, 'model_version' => 'v1'], 'catégorie inconnue'],
        'no category' => [['probability' => 0.5, 'model_version' => 'v1'], 'catégorie inconnue'],
        'probability above 1' => [['label' => 'refus', 'probability' => 1.5, 'model_version' => 'v1'], 'probabilité invalide'],
        'negative probability' => [['label' => 'refus', 'probability' => -0.1, 'model_version' => 'v1'], 'probabilité invalide'],
        'probability as text' => [['label' => 'refus', 'probability' => '0.9', 'model_version' => 'v1'], 'probabilité invalide'],
        'no model version' => [['label' => 'refus', 'probability' => 0.9], 'version du modèle'],
        'not JSON' => ['<html>Erreur</html>', 'illisible'],
    ]);

    it('turns an HTTP error into an explicit error', function () {
        Http::fake(['ml.test/*' => Http::response(['detail' => 'Unauthorized'], 401)]);

        expect(fn () => (new HttpReplyClassifier('https://ml.test'))->classify('Bonjour'))
            ->toThrow(ClassifierException::class, 'erreur 401 du service de classement');
    });

    it('gives up when the service is too slow', function () {
        Http::fake(['ml.test/*' => Http::failedConnection('cURL error 28: Operation timed out after 2001 milliseconds')]);

        expect(fn () => (new HttpReplyClassifier('https://ml.test', timeout: 2))->classify('Bonjour'))
            ->toThrow(ClassifierException::class, 'injoignable ou trop lent (2 s)');
    });

    it('never sends the text nor the token to an address in plain http outside this computer', function (string $url) {
        Http::fake();

        expect(fn () => (new HttpReplyClassifier($url, 'jeton-secret'))->classify('Bonjour'))
            ->toThrow(ClassifierException::class, 'https obligatoire');
        Http::assertNothingSent();
    })->with([
        'http://ml.example.org',
        'http://192.0.2.10:8000',
        'http://localhost.example.org',
        'http://127.0.0.1@ml.example.org',
        'ftp://ml.example.org',
        'ml.example.org',
    ]);

    it('sends to https anywhere, and to plain http on this computer only', function (string $url) {
        Http::fake(['*' => Http::response(['label' => 'autre', 'probability' => 0.5, 'model_version' => 'v1'])]);

        expect((new HttpReplyClassifier($url, 'jeton-secret'))->classify('Bonjour')->category)->toBe(ReplyCategory::Other);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer jeton-secret'));
    })->with(['https://ml.example.org', 'http://localhost:8000', 'http://127.0.0.1:8000', 'http://[::1]:8000', 'HTTP://LocalHost:8000']);
});

describe('the classifier binding', function () {
    it('classifies nothing while ML_SERVICE_URL is empty', function () {
        config(['services.ml.url' => '']);

        expect(app(ReplyClassifier::class))->toBeInstanceOf(NullReplyClassifier::class)
            ->and(app(ReplyClassifier::class)->classify('Bonjour'))->toBeNull();
    });

    it('uses the HTTP service with its configuration once the URL is set', function () {
        config(['services.ml.url' => 'https://ml.test', 'services.ml.token' => 'jeton', 'services.ml.timeout' => 3]);
        Http::fake(['ml.test/*' => Http::response(['label' => 'autre', 'probability' => 0.6, 'model_version' => 'v1'])]);

        expect(app(ReplyClassifier::class))->toBeInstanceOf(HttpReplyClassifier::class)
            ->and(app(ReplyClassifier::class)->classify('Bonjour')?->category)->toBe(ReplyCategory::Other);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer jeton'));
    });

    it('turns classification off, with a log line, when the address is plain http outside this computer', function () {
        config(['services.ml.url' => 'http://ml.example.org', 'services.ml.token' => 'jeton']);
        Log::spy();
        Http::fake();

        expect(app(ReplyClassifier::class))->toBeInstanceOf(NullReplyClassifier::class);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'ML_SERVICE_URL refused'));

        $reply = mlReply($this->application);
        ClassifyReplyJob::dispatchSync($reply->id);

        expect($reply->refresh()->predicted_label)->toBeNull()
            ->and(ActivityLog::where('action', 'classification_failed')->exists())->toBeFalse();
        Http::assertNothingSent();
    });
});

describe('the classification job', function () {
    it('stores the prediction, from the subject and the body', function () {
        $fake = fakeClassifier(mlPrediction(ReplyCategory::Interview, 0.82));
        $reply = mlReply($this->application);

        ClassifyReplyJob::dispatchSync($reply->id);

        $reply->refresh();
        expect($fake->texts)->toBe(["Re: Candidature\nSeriez-vous disponible mardi pour un appel ?"])
            ->and($reply->predicted_label)->toBe(ReplyCategory::Interview)
            ->and($reply->predicted_probability)->toBe(0.82)
            ->and($reply->model_version)->toBe('tfidf-test-1')
            ->and($reply->predicted_at)->not->toBeNull()
            ->and($reply->category())->toBe(ReplyCategory::Interview)
            ->and($this->application->refresh()->status)->toBe(ApplicationStatus::ReplyReceived, 'the prediction never changes the status');
    });

    it('also classifies an automatic reply', function () {
        fakeClassifier(mlPrediction(ReplyCategory::AutoReply, 0.97));
        $reply = mlReply($this->application, ['type' => ReplyType::AutoReply, 'body' => 'Je suis absente jusqu\'au 20.']);

        ClassifyReplyJob::dispatchSync($reply->id);

        expect($reply->refresh()->predicted_label)->toBe(ReplyCategory::AutoReply);
    });

    it('skips bounces, empty or missing texts and corrected replies', function (array $attributes) {
        $fake = fakeClassifier(mlPrediction());
        $reply = mlReply($this->application, $attributes);

        ClassifyReplyJob::dispatchSync($reply->id);

        expect($fake->texts)->toBe([])
            ->and($reply->refresh()->predicted_label)->toBeNull();
    })->with([
        'bounce' => [['type' => ReplyType::Bounce, 'body' => 'Adresse introuvable']],
        'empty text' => [['body' => '']],
        'text never downloaded' => [['body' => null]],
        'corrected by the student' => [['corrected_label' => ReplyCategory::Refusal, 'corrected_at' => now()]],
    ]);

    it('does nothing without an ML service', function () {
        config(['services.ml.url' => null]);
        $reply = mlReply($this->application);

        ClassifyReplyJob::dispatchSync($reply->id);

        expect($reply->refresh()->predicted_label)->toBeNull()
            ->and(ActivityLog::where('action', 'classification_failed')->exists())->toBeFalse();
    });

    it('does nothing when the reply was deleted meanwhile', function () {
        $fake = fakeClassifier(mlPrediction());

        ClassifyReplyJob::dispatchSync(999999);

        expect($fake->texts)->toBe([]);
    });

    it('tries again later, then logs the failure for the student without throwing', function () {
        $reply = mlReply($this->application);
        $job = new ClassifyReplyJob($reply->id);

        expect($job->tries)->toBeGreaterThan(1)
            ->and($job->backoff())->toBe([30, 300])
            ->and($job->afterCommit)->toBeTrue();

        $job->failed(new ClassifierException('service de classement injoignable ou trop lent (5 s)'));

        $log = ActivityLog::where('action', 'classification_failed')->sole();
        expect($log->user_id)->toBe($this->user->id)
            ->and($log->job_application_id)->toBe($this->application->id)
            ->and($log->details)->toBe('service de classement injoignable ou trop lent (5 s)')
            ->and($log->label())->toBe('Classement de la réponse impossible');

        // a reply deleted meanwhile: still nothing thrown
        (new ClassifyReplyJob(999999))->failed(new RuntimeException('x'));
    });
});

describe('the « à vérifier » threshold', function () {
    it('marks a hesitant prediction for review, until the student corrects it', function () {
        config(['services.ml.review_threshold' => 0.35]);
        $sure = mlReply($this->application, ['predicted_label' => ReplyCategory::Refusal, 'predicted_probability' => 0.35]);
        $unsure = mlReply($this->application, ['predicted_label' => ReplyCategory::Positive, 'predicted_probability' => 0.34]);
        $notClassified = mlReply($this->application);

        expect($sure->needsReview())->toBeFalse()
            ->and($unsure->needsReview())->toBeTrue()
            ->and($notClassified->needsReview())->toBeFalse()
            ->and($notClassified->category())->toBeNull();

        $unsure->update(['corrected_label' => ReplyCategory::Refusal, 'corrected_at' => now()]);
        expect($unsure->needsReview())->toBeFalse()
            ->and($unsure->category())->toBe(ReplyCategory::Refusal);
    });

    it('follows ML_REVIEW_THRESHOLD', function () {
        $reply = mlReply($this->application, ['predicted_label' => ReplyCategory::Refusal, 'predicted_probability' => 0.6]);

        config(['services.ml.review_threshold' => 0.7]);
        expect($reply->needsReview())->toBeTrue();

        config(['services.ml.review_threshold' => 0.5]);
        expect($reply->needsReview())->toBeFalse();
    });
});

describe('the « Candidatures » screen', function () {
    it('shows the category, its probability and « À vérifier »', function () {
        mlReply($this->application, ['subject' => 'Re: Stage', 'predicted_label' => ReplyCategory::Interview, 'predicted_probability' => 0.88]);
        mlReply($this->application, ['subject' => 'Re: Dates', 'predicted_label' => ReplyCategory::Positive, 'predicted_probability' => 0.31]);
        mlReply($this->application, ['subject' => 'Re: Suite', 'predicted_label' => ReplyCategory::AutoReply, 'predicted_probability' => 0.41,
            'corrected_label' => ReplyCategory::Refusal, 'corrected_at' => now()]);

        Livewire::actingAs($this->user)->test(Applications::class)
            ->call('show', $this->application->id)
            ->assertSee('Entretien')
            ->assertSee('88 %')
            ->assertSee('Intérêt')
            ->assertSee('31 %')
            ->assertSee('À vérifier')
            ->assertSee('corrigée')
            ->assertSee('le modèle proposait : Réponse automatique')
            ->assertDontSee('41 %')
            ->assertSee('Corriger');
    });

    it('lets the student correct the category of their reply', function () {
        $reply = mlReply($this->application, ['predicted_label' => ReplyCategory::Positive, 'predicted_probability' => 0.31]);

        Livewire::actingAs($this->user)->test(Applications::class)
            ->call('show', $this->application->id)
            ->call('correctReply', $reply->id, 'refus')
            ->assertHasNoErrors()
            ->assertSee('corrigée');

        $reply->refresh();
        expect($reply->corrected_label)->toBe(ReplyCategory::Refusal)
            ->and($reply->corrected_at)->not->toBeNull()
            ->and($reply->predicted_label)->toBe(ReplyCategory::Positive, 'the prediction is kept, to measure the model')
            ->and($reply->needsReview())->toBeFalse()
            ->and($this->application->refresh()->status)->toBe(ApplicationStatus::ReplyReceived, 'the status stays the student\'s choice')
            ->and(ActivityLog::where('action', 'reply_corrected')->where('job_application_id', $this->application->id)->value('details'))
            ->toBe('Refus (proposée : Intérêt) : Re: Candidature');
    });

    it('never lets a student correct another student\'s reply', function () {
        $other = JobApplication::factory()->sent()->for(student())->create();
        $reply = mlReply($other, ['predicted_label' => ReplyCategory::Positive, 'predicted_probability' => 0.9]);

        Livewire::actingAs($this->user)->test(Applications::class)
            ->call('correctReply', $reply->id, 'refus')
            ->assertStatus(404);

        expect($reply->refresh()->corrected_label)->toBeNull()
            ->and(ActivityLog::where('action', 'reply_corrected')->exists())->toBeFalse();
    });

    it('refuses an unknown category, and a delivery error', function () {
        $reply = mlReply($this->application);
        $bounce = mlReply($this->application, ['type' => ReplyType::Bounce, 'sender' => 'mailer-daemon@googlemail.test', 'body' => null]);

        Livewire::actingAs($this->user)->test(Applications::class)
            ->call('correctReply', $reply->id, 'peut-etre')
            ->assertHasErrors('category');
        Livewire::actingAs($this->user)->test(Applications::class)
            ->call('correctReply', $bounce->id, 'refus')
            ->assertStatus(404);

        expect($reply->refresh()->corrected_label)->toBeNull()
            ->and($bounce->refresh()->corrected_label)->toBeNull();
    });

    it('shows the badges of the demo account and lets a visitor correct one, without any email', function () {
        $mailbox = fakeMailbox();
        $demo = app(DemoAccount::class)->reset();
        $replies = Reply::whereIn('job_application_id', $demo->jobApplications()->select('id'))->get();
        $unsure = $replies->first(fn (Reply $reply) => $reply->needsReview());

        expect($replies->whereNotNull('predicted_label'))->toHaveCount($replies->count())
            ->and($unsure)->not->toBeNull()
            ->and($replies->whereNotNull('corrected_label'))->toHaveCount(1);

        Livewire::actingAs($demo)->test(Applications::class)
            ->call('show', $unsure->job_application_id)
            ->assertSee('À vérifier')
            ->call('correctReply', $unsure->id, 'entretien')
            ->assertHasNoErrors();

        expect($unsure->refresh()->corrected_label)->toBe(ReplyCategory::Interview)
            ->and($mailbox->sent)->toBe([])
            ->and($mailbox->drafts)->toBe([]);
    });
});

describe('ml:classify-replies', function () {
    it('queues the replies not classified yet, never the corrected ones', function () {
        config(['services.ml.url' => 'https://ml.test']);
        Queue::fake();
        $new = mlReply($this->application);
        $auto = mlReply($this->application, ['type' => ReplyType::AutoReply, 'body' => 'Absent jusqu\'au 20.']);
        $classified = mlReply($this->application, ['predicted_label' => ReplyCategory::Refusal, 'predicted_probability' => 0.9]);
        $corrected = mlReply($this->application, ['predicted_label' => ReplyCategory::Refusal, 'predicted_probability' => 0.9, 'corrected_label' => ReplyCategory::Other]);
        mlReply($this->application, ['body' => '']);
        mlReply($this->application, ['body' => null]);
        mlReply($this->application, ['type' => ReplyType::Bounce, 'body' => 'Adresse introuvable']);

        $this->artisan('ml:classify-replies')->expectsOutputToContain('2 réponse(s) envoyée(s)')->assertSuccessful();

        $queued = fn () => collect(Queue::pushed(ClassifyReplyJob::class))->pluck('replyId')->sort()->values()->all();
        expect($queued())->toBe([$new->id, $auto->id]);

        $this->artisan('ml:classify-replies', ['--force' => true])->expectsOutputToContain('3 réponse(s) envoyée(s)')->assertSuccessful();
        expect($queued())->not->toContain($corrected->id)
            ->and(array_count_values($queued())[$classified->id])->toBe(1);
    });

    it('classifies the history of one student only', function () {
        config(['services.ml.url' => 'https://ml.test']);
        Queue::fake();
        $mine = mlReply($this->application);
        mlReply(JobApplication::factory()->sent()->for(User::factory()->create())->create());

        $this->artisan('ml:classify-replies', ['--user' => $this->user->id])->assertSuccessful();
        $this->artisan('ml:classify-replies', ['--user' => 'abc'])->assertFailed();

        Queue::assertPushed(ClassifyReplyJob::class, 1);
        Queue::assertPushed(ClassifyReplyJob::class, fn (ClassifyReplyJob $job) => $job->replyId === $mine->id);
    });

    it('refuses to run without an ML service', function () {
        config(['services.ml.url' => '']);
        Queue::fake();
        mlReply($this->application);

        $this->artisan('ml:classify-replies')->expectsOutputToContain('ML_SERVICE_URL')->assertFailed();

        Queue::assertNothingPushed();
    });

    it('refuses to run when the address is plain http outside this computer', function () {
        config(['services.ml.url' => 'http://ml.example.org']);
        Queue::fake();
        mlReply($this->application);

        $this->artisan('ml:classify-replies')->expectsOutputToContain('https obligatoire')->assertFailed();

        Queue::assertNothingPushed();
    });
});

it('can undo and replay the migration of the prediction columns', function () {
    // DDL inside the test transaction: only SQLite rolls it back
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('SQLite seulement');
    }
    $migration = require database_path('migrations/2026_12_03_100000_add_prediction_to_replies_table.php');
    $columns = ['predicted_label', 'predicted_probability', 'model_version', 'predicted_at', 'corrected_label', 'corrected_at'];
    mlReply($this->application, ['predicted_label' => ReplyCategory::Refusal, 'predicted_probability' => 0.9]);

    $migration->down();
    expect(Schema::hasColumns('replies', $columns))->toBeFalse()
        ->and(Schema::hasColumn('replies', 'body'))->toBeTrue()
        ->and(Reply::count())->toBe(1);

    $migration->up();
    expect(Schema::hasColumns('replies', $columns))->toBeTrue();
});

it('refuses, in the service itself, to correct the reply of another student', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $company = Company::factory()->create();
    $application = JobApplication::factory()->sent(3)->for($owner)->create(['company_siren' => $company->siren]);
    $reply = $application->replies()->create(['type' => ReplyType::Reply, 'sender' => 'rh@fictive.test',
        'subject' => 'Re: Candidature', 'body' => 'Merci, nous revenons vers vous.', 'message_id' => '<z@fictive.test>',
        'received_at' => now()]);

    expect(fn () => app(ReplyCorrector::class)->correct($other, $reply, ReplyCategory::Positive))
        ->toThrow(AuthorizationException::class);
    expect($reply->fresh()->corrected_label)->toBeNull();
});

it('falls back to the default threshold for an empty or out-of-range value', function (?string $value, float $expected) {
    putenv($value === null ? 'ML_REVIEW_THRESHOLD' : "ML_REVIEW_THRESHOLD=$value");
    $_ENV['ML_REVIEW_THRESHOLD'] = $_SERVER['ML_REVIEW_THRESHOLD'] = $value;
    $config = require base_path('config/services.php');

    expect($config['ml']['review_threshold'])->toBe($expected);
    putenv('ML_REVIEW_THRESHOLD');
    unset($_ENV['ML_REVIEW_THRESHOLD'], $_SERVER['ML_REVIEW_THRESHOLD']);
})->with([
    'vide' => ['', 0.35],
    'zéro' => ['0', 0.35],
    'au-dessus de 1' => ['1.5', 0.35],
    'pas un nombre' => ['beaucoup', 0.35],
    'valide' => ['0.5', 0.5],
]);
