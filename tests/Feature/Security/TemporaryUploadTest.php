<?php

use App\Livewire\Onboarding;
use App\Services\DemoAccount;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Livewire\Livewire;

/**
 * Audit finding SP-02: Livewire keeps every upload in a temporary folder before the questionnaire validates it.
 * Its default accepts any file up to 12 MB, 60 times a minute, and the public demo account (one click, no sign-up)
 * could ask for an upload address: anybody could fill the disk of the server.
 */
beforeEach(function () {
    // in tests Livewire writes its temporary files to this disk
    Storage::fake('tmp-for-tests');
    // what the questionnaire gives to the browser once an upload is allowed: a signed address, valid 5 minutes
    $this->uploadUrl = fn (): string => app(GenerateSignedUploadUrl::class)->forLocal();
});

it('never gives an upload address to the demo account', function () {
    Livewire::actingAs(app(DemoAccount::class)->reset())
        ->test(Onboarding::class)
        ->call('_startUpload', 'cv', [['name' => 'cv.pdf', 'size' => 1000, 'type' => 'application/pdf']], false)
        ->assertNotDispatched('upload:generatedSignedUrl')
        // the browser is told the upload was refused, so that its « envoi du fichier… » state ends
        ->assertDispatched('upload:errored');
});

it('still gives one to a student', function () {
    Livewire::actingAs(student())
        ->test(Onboarding::class)
        ->call('_startUpload', 'cv', [['name' => 'cv.pdf', 'size' => 1000, 'type' => 'application/pdf']], false)
        ->assertDispatched('upload:generatedSignedUrl');
});

it('refuses a temporary file that is not a PDF', function () {
    $this->actingAs(student())
        ->postJson(($this->uploadUrl)(), ['files' => [UploadedFile::fake()->create('outil.exe', 200, 'application/x-msdownload')]])
        ->assertUnprocessable();

    expect(Storage::disk('tmp-for-tests')->allFiles())->toBeEmpty();
});

it('refuses a temporary PDF bigger than 5 MB, the limit of the questionnaire', function () {
    $this->actingAs(student())
        ->postJson(($this->uploadUrl)(), ['files' => [UploadedFile::fake()->create('cv.pdf', 6000, 'application/pdf')]])
        ->assertUnprocessable();

    expect(Storage::disk('tmp-for-tests')->allFiles())->toBeEmpty();
});

it('accepts a normal CV', function () {
    $this->actingAs(student())
        ->postJson(($this->uploadUrl)(), ['files' => [UploadedFile::fake()->create('cv.pdf', 300, 'application/pdf')]])
        ->assertOk()
        ->assertJsonCount(1, 'paths');
});

it('limits the uploads to 10 a minute', function () {
    $this->actingAs(student());
    $url = ($this->uploadUrl)();

    for ($i = 0; $i < 10; $i++) {
        $this->postJson($url, ['files' => [UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')]])->assertOk();
    }

    $this->postJson($url, ['files' => [UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')]])->assertTooManyRequests();
});

it('refuses an upload without a signed address', function () {
    $this->actingAs(student())
        ->postJson(route('livewire.upload-file'), ['files' => [UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')]])
        ->assertUnauthorized();
});
