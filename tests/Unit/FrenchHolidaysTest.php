<?php

use App\Services\FrenchHolidays;
use Carbon\CarbonImmutable;

it('gives the 11 French public holidays of a year, Easter-based ones included', function (int $year, array $easterBased) {
    $holidays = FrenchHolidays::forYear($year);

    expect($holidays)->toHaveCount(11)
        ->toContain("$year-01-01", "$year-05-01", "$year-05-08", "$year-07-14", "$year-08-15", "$year-11-01", "$year-11-11", "$year-12-25")
        ->toContain(...$easterBased);
})->with([
    // Easter Monday, Ascension Day, Whit Monday (official calendar)
    '2026' => [2026, ['2026-04-06', '2026-05-14', '2026-05-25']],
    '2027' => [2027, ['2027-03-29', '2027-05-06', '2027-05-17']],
    '2028' => [2028, ['2028-04-17', '2028-05-25', '2028-06-05']],
    '2030' => [2030, ['2030-04-22', '2030-05-30', '2030-06-10']],
]);

it('no longer takes the wrong 2027 dates of the old hand-written list for holidays', function () {
    // the old list had Easter on 4 April 2027 instead of 28 March
    foreach (['2027-04-05', '2027-05-13', '2027-05-24'] as $day) {
        expect(FrenchHolidays::includes(CarbonImmutable::parse($day)))->toBeFalse($day);
    }
});

it('finds Easter on the same day as PHP\'s calendar extension, for two centuries', function () {
    for ($year = 1970; $year <= 2200; $year++) {
        $expected = CarbonImmutable::create($year, 3, 21)->addDays(easter_days($year))->toDateString();
        expect(FrenchHolidays::easterSunday($year)->toDateString())->toBe($expected, (string) $year);
    }
})->skip(! function_exists('easter_days'), 'calendar extension missing');

it('says whether a given day is a holiday, whatever its time', function () {
    expect(FrenchHolidays::includes(CarbonImmutable::parse('2027-03-29 23:59')))->toBeTrue()
        ->and(FrenchHolidays::includes(CarbonImmutable::parse('2027-03-30 00:00')))->toBeFalse();
});
