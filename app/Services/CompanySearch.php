<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\JobApplication;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Finds companies around the student with the free government API
 * (recherche-entreprises.api.gouv.fr), adds them to the shared catalog,
 * and creates one "to review" application per company for this student.
 * Programs that look for IT departments (SISR) also get the organizations of 20 employees or more, any activity.
 */
class CompanySearch
{
    private const API = 'https://recherche-entreprises.api.gouv.fr/near_point';

    /** Sole traders (nature juridique 1000) rarely take interns. */
    private const SOLE_TRADER = '1000';

    /** Headcount codes from INSEE: 11 = 10 to 19 employees and above. */
    private const HEADCOUNTS = [
        'NN' => '?', '00' => '0', '01' => '1-2', '02' => '3-5', '03' => '6-9', '11' => '10-19', '12' => '20-49',
        '21' => '50-99', '22' => '100-199', '31' => '200-249', '32' => '250-499', '41' => '500-999',
        '42' => '1000-1999', '51' => '2000-4999', '52' => '5000-9999', '53' => '10000+',
    ];

    /**
     * Headcount codes of 20 employees or more. Below, an organization outside IT rarely has its own IT staff:
     * its IT is run by a company the search already targets by activity code.
     */
    private const IT_DEPARTMENT_HEADCOUNTS = ['12', '21', '22', '31', '32', '41', '42', '51', '52', '53'];

    /** An IT department is a good SISR internship, after the managed services and hosting companies (A). */
    private const IT_DEPARTMENT_PRIORITY = 'B';

    /**
     * @return int number of new applications created
     */
    public function searchFor(User $user, int $maxPages = 40): int
    {
        $profile = $user->profile()->with('program.nafCodes')->firstOrFail();
        $priorities = $profile->program->nafCodes->mapWithKeys(fn ($naf) => [$naf->code => $naf->pivot->priority])->all();
        if ($priorities === []) {
            return 0;
        }

        $companies = $this->searchPages($user, $profile, ['activite_principale' => implode(',', array_keys($priorities))], $priorities, false, $maxPages);
        $created = $companies['created'];
        $notes = $companies['error'] === null ? [] : ["recherche interrompue : {$companies['error']}"];
        $itDepartments = null;

        if ($profile->program->searches_it_departments) {
            // all activities, 20 employees or more: town halls, hospitals, schools, factories... The filters of this
            // search are checked again on every result: an error or an ignored filter never adds a wrong company,
            // and never stops the search by activity code above.
            $departments = $this->searchPages($user, $profile, ['tranche_effectif_salarie' => implode(',', self::IT_DEPARTMENT_HEADCOUNTS)], $priorities, true, $maxPages);
            $created += $departments['created'];
            $itDepartments = $departments['it_departments'];
            if ($departments['error'] !== null) {
                $notes[] = "recherche des services informatiques interrompue : {$departments['error']}";
                Log::warning('Company search: the IT department search failed', ['user' => $user->id, 'error' => $departments['error']]);
            }
            if ($departments['unfiltered']) {
                $notes[] = 'l\'API n\'a pas filtré l\'effectif : les organisations de moins de 20 salariés ont été écartées';
                Log::warning('Company search: the API ignored the headcount filter', ['user' => $user->id]);
            }
        }

        $message = "$created nouvelle(s) entreprise(s) trouvée(s) dans un rayon de {$profile->radius_km} km";
        if ($itDepartments !== null) {
            $message .= ", dont $itDepartments service(s) informatique(s) d'organisations de 20 salariés ou plus";
        }
        if ($notes !== []) {
            $message .= ' ('.implode(' ; ', $notes).')';
        }
        ActivityLog::record($user, 'company_search', $message);

        return $created;
    }

    /**
     * Reads every page of one search and imports its results.
     *
     * @param  array<string, string>  $filters
     * @param  array<string, string>  $priorities  activity code => program priority
     * @param  bool  $itDepartments  search of the IT departments: results under 20 employees are left out
     * @return array{created: int, it_departments: int, error: string|null, unfiltered: bool}
     */
    private function searchPages(User $user, Profile $profile, array $filters, array $priorities, bool $itDepartments, int $maxPages): array
    {
        $outcome = ['created' => 0, 'it_departments' => 0, 'error' => null, 'unfiltered' => false];
        $page = 1;
        $totalPages = 1;
        while ($page <= min($totalPages, $maxPages)) {
            $data = $this->fetchPage($profile, $filters, $page);
            if (is_string($data)) {
                $outcome['error'] = $data;
                break;
            }
            $totalPages = (int) ($data['total_pages'] ?? 1);
            foreach ($data['results'] ?? [] as $result) {
                if ($itDepartments && ! in_array((string) ($result['tranche_effectif_salarie'] ?? ''), self::IT_DEPARTMENT_HEADCOUNTS, true)) {
                    $outcome['unfiltered'] = true;

                    continue;
                }
                $imported = $this->importResult($user, $profile, $result, $priorities, $itDepartments);
                $outcome['created'] += $imported === null ? 0 : 1;
                $outcome['it_departments'] += $imported === 'it_department' ? 1 : 0;
            }
            $page++;
            usleep(200_000); // the API allows about 7 requests per second
        }

        return $outcome;
    }

    /**
     * @param  array<string, string>  $filters
     * @return array<string, mixed>|string the page, or why it could not be read
     */
    private function fetchPage(Profile $profile, array $filters, int $page): array|string
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $response = Http::timeout(30)->get(self::API, [
                    'lat' => $profile->latitude,
                    'long' => $profile->longitude,
                    'radius' => $profile->radius_km,
                    ...$filters,
                    'per_page' => 25,
                    'page' => $page,
                ]);
            } catch (\Throwable) {
                return 'API injoignable';
            }
            if ($response->status() === 429) {
                sleep(2 * $attempt);

                continue;
            }
            if (! $response->successful()) {
                return "réponse HTTP {$response->status()} de l'API";
            }
            $data = $response->json();
            if (! is_array($data)) {
                return 'réponse illisible de l\'API';
            }

            /** @var array<string, mixed> $data */
            return $data;
        }

        return 'trop de requêtes, réessayé 3 fois';
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, string>  $priorities
     * @return 'company'|'it_department'|null the kind of application created, null when none was
     */
    private function importResult(User $user, Profile $profile, array $result, array $priorities, bool $itDepartments = false): ?string
    {
        if ((string) ($result['nature_juridique'] ?? '') === self::SOLE_TRADER || empty($result['siren'])) {
            return null;
        }

        $establishment = $this->closestActiveEstablishment($result, $profile->latitude, $profile->longitude);
        if ($establishment === null || $establishment['distance'] > $profile->radius_km) {
            return null;
        }

        $naf = $establishment['activite_principale'] ?? $result['activite_principale'] ?? null;
        $headcountCode = $establishment['tranche_effectif_salarie'] ?? $result['tranche_effectif_salarie'] ?? 'NN';

        // an activity the program targets keeps its own priority, whichever search found it; any other one is an
        // IT department, and only where 20 people or more work: a small branch of a big company has no IT staff
        $itDepartment = $itDepartments && ! isset($priorities[$naf]);
        if ($itDepartment && ! in_array($headcountCode, self::IT_DEPARTMENT_HEADCOUNTS, true)) {
            return null;
        }

        $company = Company::firstOrNew(['siren' => $result['siren']]);
        $company->fill([
            'name' => mb_convert_case(mb_strtolower($result['nom_complet'] ?? $result['siren']), MB_CASE_TITLE),
            'naf_code' => $naf,
            'headcount' => self::HEADCOUNTS[$headcountCode] ?? $headcountCode,
            'address' => $establishment['adresse'] ?? null,
            'postal_code' => $establishment['code_postal'] ?? null,
            'city' => isset($establishment['libelle_commune']) ? mb_convert_case(mb_strtolower($establishment['libelle_commune']), MB_CASE_TITLE) : null,
            'latitude' => $establishment['latitude'],
            'longitude' => $establishment['longitude'],
        ]);
        $company->save();

        if ($company->blocked) {
            return null;
        }

        $application = JobApplication::firstOrCreate(
            ['user_id' => $user->id, 'company_siren' => $company->siren],
            [
                'status' => ApplicationStatus::PendingReview,
                'priority' => $itDepartment ? self::IT_DEPARTMENT_PRIORITY : $this->priority($priorities[$naf] ?? 'C', $headcountCode),
                'distance_km' => round($establishment['distance'], 1),
            ],
        );
        if (! $application->wasRecentlyCreated) {
            return null;
        }

        return $itDepartment ? 'it_department' : 'company';
    }

    /**
     * The API returns the company and its establishments near the point: keep the closest open one.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>|null
     */
    private function closestActiveEstablishment(array $result, float $lat, float $lon): ?array
    {
        $candidates = $result['matching_etablissements'] ?? [];
        if (! $candidates && isset($result['siege'])) {
            $candidates = [$result['siege']];
        }

        $best = null;
        foreach ($candidates as $establishment) {
            if (($establishment['etat_administratif'] ?? 'A') !== 'A' || ! isset($establishment['latitude'], $establishment['longitude'])) {
                continue;
            }
            $establishment['latitude'] = (float) $establishment['latitude'];
            $establishment['longitude'] = (float) $establishment['longitude'];
            $establishment['distance'] = Geocoder::distanceKm($lat, $lon, $establishment['latitude'], $establishment['longitude']);
            if ($best === null || $establishment['distance'] < $best['distance']) {
                $best = $establishment;
            }
        }

        return $best;
    }

    /**
     * Program priority, adjusted by size: unknown or no employees = one level lower,
     * 10 employees or more (more chances to find a tutor) = one level higher.
     */
    public function priority(string $programPriority, string $headcountCode): string
    {
        $levels = ['A', 'B', 'C'];
        $index = array_search($programPriority, $levels, true);
        $index = $index === false ? 2 : $index;
        if (in_array($headcountCode, ['NN', '00', ''], true)) {
            $index++;
        } elseif ($headcountCode >= '11') {
            $index--;
        }

        return $levels[max(0, min(2, $index))];
    }
}
