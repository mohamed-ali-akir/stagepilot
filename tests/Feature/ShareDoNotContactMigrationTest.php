<?php

use App\Enums\ApplicationStatus;
use App\Models\Company;
use App\Models\JobApplication;

it('unblocks the companies one student alone had blocked, and keeps the ones two students blocked', function () {
    $alone = Company::factory()->create(['blocked' => true]);
    JobApplication::factory()->for(student())->create(['company_siren' => $alone->siren, 'status' => ApplicationStatus::DoNotContact]);
    $twice = Company::factory()->create(['blocked' => true]);
    foreach ([student(), student()] as $student) {
        JobApplication::factory()->for($student)->create(['company_siren' => $twice->siren, 'status' => ApplicationStatus::DoNotContact]);
    }
    $open = Company::factory()->create(['blocked' => false]);

    (require database_path('migrations/2026_12_14_100000_share_do_not_contact_from_two_students.php'))->up();

    expect($alone->refresh()->blocked)->toBeFalse()
        ->and($twice->refresh()->blocked)->toBeTrue()
        ->and($open->refresh()->blocked)->toBeFalse();
});
