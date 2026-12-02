<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/**
 * Audit finding SP-07: the private disk (CVs) had Laravel's « serve » option on. It adds two public routes,
 * GET and PUT /storage/{path}, protected only by a signature made with APP_KEY. The application never creates
 * such links: the routes only widened what a leaked key would give (reading every CV, writing files).
 */
it('does not expose any route to the private files', function () {
    expect(Route::has('storage.local'))->toBeFalse()
        ->and(Route::has('storage.local.upload'))->toBeFalse();
});

it('answers 404 to a request for a CV, whatever the signature', function () {
    Storage::disk('local')->put('cvs/cv-1.pdf', '%PDF-1.4');
    try {
        $this->get('/storage/cvs/cv-1.pdf?expires=4102444800&signature=abc')->assertNotFound();
        $this->put('/storage/cvs/cv-1.pdf?expires=4102444800&signature=abc')->assertNotFound();
    } finally {
        Storage::disk('local')->delete('cvs/cv-1.pdf');
    }
});
