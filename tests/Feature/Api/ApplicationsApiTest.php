<?php

use App\Enums\ApplicationStatus;
use App\Enums\ReplyType;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\JobApplication;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->student = student();
    $this->mine = JobApplication::factory()->for($this->student)->count(3)->create(['status' => ApplicationStatus::Sent, 'sent_at' => now()->subDays(2)]);
    $this->other = JobApplication::factory()->for(student())->create(['status' => ApplicationStatus::Sent]);
});

describe('authentication', function () {
    it('refuses visitors with HTTP 401 in JSON', function (string $method, string $uri) {
        $this->json($method, $uri)->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
    })->with([
        ['GET', '/api/v1/applications'],
        ['GET', '/api/v1/stats'],
        ['PATCH', '/api/v1/applications/1/status'],
    ]);

    it('refuses an account whose email is not verified, as the web pages do', function () {
        $this->student->forceFill(['email_verified_at' => null])->save();
        $token = $this->student->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/applications')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/stats')->assertForbidden();
        $this->withToken($token)->patchJson("/api/v1/applications/{$this->mine[0]->id}/status", ['status' => 'interview'])->assertForbidden();
        expect($this->mine[0]->refresh()->status)->toBe(ApplicationStatus::Sent);
    });

    it('answers 403 in JSON to an unverified account even without "Accept: application/json"', function () {
        $this->student->forceFill(['email_verified_at' => null])->save();
        $token = $this->student->createToken('test')->plainTextToken;

        // a plain curl call: no Accept header, so Laravel's "verified" would redirect (302) to an HTML page
        $this->withToken($token)->get('/api/v1/applications')
            ->assertForbidden()
            ->assertJson(['message' => 'Your email address is not verified.']);
        $this->withToken($token)->patch("/api/v1/applications/{$this->mine[0]->id}/status", ['status' => 'interview'])
            ->assertForbidden()
            ->assertHeader('Content-Type', 'application/json');
        expect($this->mine[0]->refresh()->status)->toBe(ApplicationStatus::Sent);
    });

    it('accepts a personal token (Authorization: Bearer)', function () {
        $token = $this->student->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/applications')->assertOk()->assertJsonCount(3, 'data');
    });

    it('creates a token with an artisan command, never for the demo account', function () {
        $this->artisan('stagepilot:api-token', ['email' => $this->student->email])->assertSuccessful();
        $this->artisan('stagepilot:api-token', ['email' => 'inconnu@example.com'])->assertFailed();

        expect($this->student->tokens()->count())->toBe(1);
    });

    it('gives the command\'s token an expiry date and only the rights asked for', function () {
        $this->artisan('stagepilot:api-token', ['email' => $this->student->email])->assertSuccessful();
        $this->artisan('stagepilot:api-token', ['email' => $this->student->email, '--read-only' => true, '--days' => 7])->assertSuccessful();
        $this->artisan('stagepilot:api-token', ['email' => $this->student->email, '--days' => 0])->assertFailed();

        [$full, $readOnly] = $this->student->tokens()->orderBy('id')->get();
        expect($full->abilities)->toBe(['read', 'write'])
            ->and($full->expires_at->isSameDay(now()->addDays(30)))->toBeTrue()
            ->and($readOnly->abilities)->toBe(['read'])
            ->and($readOnly->expires_at->isSameDay(now()->addDays(7)))->toBeTrue();
    });

    it('refuses an expired token', function () {
        $token = $this->student->createToken('old', ['read', 'write'], now()->subMinute())->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/applications')->assertUnauthorized();
    });

    it('lets a read-only token read but not change a status', function () {
        $token = $this->student->createToken('lecture', ['read'], now()->addDay())->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/applications')->assertOk();
        $this->withToken($token)->patchJson("/api/v1/applications/{$this->mine[0]->id}/status", ['status' => 'interview'])->assertForbidden();

        expect($this->mine[0]->fresh()->status)->toBe(ApplicationStatus::Sent);
    });

    it('refuses to read with a token that has not the "read" right', function (string $uri) {
        $token = $this->student->createToken('sans-lecture', ['write'], now()->addDay())->plainTextToken;

        $this->withToken($token)->getJson(str_replace('{id}', (string) $this->mine[0]->id, $uri))->assertForbidden();
    })->with(['/api/v1/applications', '/api/v1/applications/{id}', '/api/v1/companies', '/api/v1/stats']);

    it('still lets the Vue module read with the session cookie', function () {
        $this->actingAs($this->student)->getJson('/api/v1/applications')->assertOk();
    });

    it('still lets the Vue module change a status with the session cookie', function () {
        $this->actingAs($this->student)
            ->patchJson("/api/v1/applications/{$this->mine[0]->id}/status", ['status' => 'interview'])
            ->assertOk();
    });
});

describe('GET /api/v1/applications', function () {
    it('lists only the student\'s own applications, with their company, paginated', function () {
        Sanctum::actingAs($this->student, ['read']);

        $this->getJson('/api/v1/applications?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonStructure(['data' => [['id', 'status' => ['value', 'label', 'color'], 'company' => ['siren', 'name', 'city'], 'sent_at']], 'links', 'meta'])
            ->assertJsonMissing(['id' => $this->other->id]);
    });

    it('filters by status and by company name or city', function () {
        Sanctum::actingAs($this->student, ['read']);
        $target = JobApplication::factory()->for($this->student)->create([
            'status' => ApplicationStatus::Interview,
            'company_siren' => Company::factory()->create(['name' => 'Vinium', 'city' => 'Beaune'])->siren,
        ]);

        $this->getJson('/api/v1/applications?status=interview,positive')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->id);
        $this->getJson('/api/v1/applications?search=beaune')->assertJsonCount(1, 'data')->assertJsonPath('data.0.company.name', 'Vinium');
    });

    it('counts the real replies only, in the list as in the detail', function () {
        Sanctum::actingAs($this->student, ['read']);
        $application = $this->mine[0];
        foreach ([ReplyType::Reply, ReplyType::AutoReply, ReplyType::Bounce] as $type) {
            $application->replies()->create(['type' => $type, 'sender' => 'contact@kiwo.test', 'received_at' => now()]);
        }

        $listed = collect($this->getJson('/api/v1/applications')->json('data'))->firstWhere('id', $application->id);

        expect($listed['replies_count'])->toBe(1);
        $this->getJson("/api/v1/applications/{$application->id}")->assertJsonPath('data.replies_count', 1);

        // the answer to a status change describes the application the same way
        Sanctum::actingAs($this->student, ['read', 'write']);
        $this->patchJson("/api/v1/applications/{$application->id}/status", ['status' => 'interview'])
            ->assertOk()->assertJsonPath('data.replies_count', 1);
    });

    it('rejects an unknown status filter with HTTP 422', function () {
        Sanctum::actingAs($this->student, ['read']);

        $this->getJson('/api/v1/applications?status=sent,nimporte')->assertUnprocessable();
    });

    it('never exposes the student\'s Gmail password nor internal notes', function () {
        Sanctum::actingAs($this->student, ['read']);

        $json = $this->getJson('/api/v1/applications')->getContent();

        expect($json)->not->toContain('gmail_app_password')->not->toContain('notes')->not->toContain('abcdefghijklmnop');
    });
});

describe('search', function () {
    it('searches % and _ as plain characters, not as wildcards', function () {
        Sanctum::actingAs($this->student, ['read']);
        $target = JobApplication::factory()->for($this->student)->create([
            'company_siren' => Company::factory()->create(['name' => 'Web_100%', 'city' => 'Dijon'])->siren,
        ]);
        JobApplication::factory()->for($this->student)->create([
            'company_siren' => Company::factory()->create(['name' => 'WebX1000', 'city' => 'Dijon'])->siren,
        ]);

        $this->getJson('/api/v1/applications?search=%25')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->id);
        $this->getJson('/api/v1/applications?search=Web_1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->id);
        $this->getJson('/api/v1/applications?search=dijon')->assertJsonCount(2, 'data');
    });
});

describe('GET /api/v1/applications/{id}', function () {
    it('shows one of the student\'s applications', function () {
        Sanctum::actingAs($this->student, ['read']);

        $this->getJson('/api/v1/applications/'.$this->mine[0]->id)->assertOk()->assertJsonPath('data.id', $this->mine[0]->id);
    });

    it('forbids another student\'s application with HTTP 403', function () {
        Sanctum::actingAs($this->student, ['read']);

        $this->getJson('/api/v1/applications/'.$this->other->id)->assertForbidden();
    });

    it('answers HTTP 404 for an application that does not exist', function () {
        Sanctum::actingAs($this->student, ['read']);

        $this->getJson('/api/v1/applications/999999')->assertNotFound();
    });
});

describe('PATCH /api/v1/applications/{id}/status', function () {
    it('sets a status chosen by the student and logs it', function () {
        Sanctum::actingAs($this->student, ['read', 'write']);
        $application = $this->mine[0];

        $this->patchJson("/api/v1/applications/{$application->id}/status", ['status' => 'interview'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'interview')
            ->assertJsonPath('data.status.label', 'Entretien');

        expect($application->fresh()->status)->toBe(ApplicationStatus::Interview)
            ->and(ActivityLog::where('action', 'status_changed')->where('job_application_id', $application->id)->exists())->toBeTrue();
    });

    it('applies the same business rules as the screen ("ne pas contacter" is shared once two students chose it)', function () {
        Sanctum::actingAs($this->student, ['read', 'write']);
        $application = $this->mine[0];
        JobApplication::factory()->for(student())->create(['company_siren' => $application->company_siren, 'status' => ApplicationStatus::DoNotContact]);

        $this->patchJson("/api/v1/applications/{$application->id}/status", ['status' => 'do_not_contact'])->assertOk();
        $this->patchJson("/api/v1/applications/{$this->mine[1]->id}/status", ['status' => 'internship_secured'])->assertOk();

        expect($application->company->fresh()->blocked)->toBeTrue()
            ->and($this->student->profile->fresh()->paused)->toBeTrue()
            ->and($this->student->profile->fresh()->internship_found_at)->not->toBeNull();
    });

    it('does not let one student block a company for the others, and undoes a wrong click', function () {
        Sanctum::actingAs($this->student, ['read', 'write']);
        $application = $this->mine[0];
        $uri = "/api/v1/applications/{$application->id}/status";

        // one student alone: their own application is set aside, the company stays open to the others
        $this->patchJson($uri, ['status' => 'do_not_contact'])->assertOk();
        expect($application->company->fresh()->blocked)->toBeFalse()
            ->and($application->fresh()->status)->toBe(ApplicationStatus::DoNotContact);

        // a second student: blocked for everyone
        JobApplication::factory()->for(student())->create(['company_siren' => $application->company_siren, 'status' => ApplicationStatus::DoNotContact]);
        $this->patchJson($uri, ['status' => 'negative'])->assertOk();
        $this->patchJson($uri, ['status' => 'do_not_contact'])->assertOk();
        expect($application->company->fresh()->blocked)->toBeTrue();

        // back to one student: open again
        $this->patchJson($uri, ['status' => 'negative'])->assertOk();
        expect($application->company->fresh()->blocked)->toBeFalse();
    });

    it('refuses a status the application sets itself, with HTTP 422', function (string $status) {
        Sanctum::actingAs($this->student, ['read', 'write']);

        $this->patchJson("/api/v1/applications/{$this->mine[0]->id}/status", ['status' => $status])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    })->with(['sent', 'ready', 'pending_review', '', 'nimporte']);

    it('forbids changing another student\'s application, with HTTP 403', function () {
        Sanctum::actingAs($this->student, ['read', 'write']);

        $this->patchJson("/api/v1/applications/{$this->other->id}/status", ['status' => 'interview'])->assertForbidden();

        expect($this->other->fresh()->status)->toBe(ApplicationStatus::Sent);
    });
});

describe('GET /api/v1/companies', function () {
    it('lists only the companies the student applied to', function () {
        Sanctum::actingAs($this->student, ['read']);

        $this->getJson('/api/v1/companies')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonMissing(['siren' => $this->other->company_siren]);
    });
});

it('limits each student to 60 requests a minute (HTTP 429)', function () {
    Sanctum::actingAs($this->student, ['read']);

    for ($i = 0; $i < 60; $i++) {
        $this->getJson('/api/v1/companies')->assertOk();
    }

    $this->getJson('/api/v1/companies')->assertTooManyRequests();
});
