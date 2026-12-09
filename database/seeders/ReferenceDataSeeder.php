<?php

namespace Database\Seeders;

use App\Models\NafCode;
use App\Models\Program;
use Illuminate\Database\Seeder;

/**
 * Study programs and the NAF codes each one targets (A = best fit, C = last resort).
 * Taken from the Python prototype (config.py).
 */
class ReferenceDataSeeder extends Seeder
{
    public const NAF_CODES = [
        '62.01Z' => 'Programmation informatique',
        '62.02A' => 'Conseil en systèmes et logiciels informatiques',
        '62.03Z' => 'Gestion d\'installations informatiques',
        '62.09Z' => 'Autres activités informatiques',
        '63.11Z' => 'Traitement de données, hébergement',
        '58.21Z' => 'Édition de jeux électroniques',
        '58.29A' => 'Édition de logiciels système et de réseau',
        '58.29C' => 'Édition de logiciels applicatifs',
        '61.10Z' => 'Télécommunications filaires',
        '61.20Z' => 'Télécommunications sans fil',
        '61.90Z' => 'Autres activités de télécommunication',
        '46.51Z' => 'Commerce de gros d\'ordinateurs et de logiciels (intégrateurs)',
        '46.52Z' => 'Commerce de gros de composants électroniques et de télécommunication',
        '47.41Z' => 'Commerce de détail d\'ordinateurs et de logiciels',
        '73.11Z' => 'Activités des agences de publicité (agences web)',
        '95.11Z' => 'Réparation d\'ordinateurs',
    ];

    public const PROGRAMS = [
        'BTS SIO option SLAM' => [
            '62.01Z' => 'A', '58.29C' => 'A', '62.02A' => 'A',
            '58.29A' => 'B', '62.09Z' => 'B', '63.11Z' => 'B', '73.11Z' => 'B', '58.21Z' => 'B',
            '62.03Z' => 'C', '95.11Z' => 'C',
        ],
        // Infrastructure and networks: managed services and hosting first, then telecoms and the integrators who
        // sell and install hardware, then retail shops.
        'BTS SIO option SISR' => [
            '62.03Z' => 'A', '62.02A' => 'A', '63.11Z' => 'A',
            '62.09Z' => 'B', '95.11Z' => 'B', '61.10Z' => 'B', '61.20Z' => 'B', '61.90Z' => 'B', '46.51Z' => 'B', '62.01Z' => 'B',
            '58.29A' => 'C', '46.52Z' => 'C', '47.41Z' => 'C',
        ],
        'BUT Informatique' => [
            '62.01Z' => 'A', '58.29C' => 'A', '62.02A' => 'A',
            '58.29A' => 'B', '62.09Z' => 'B', '63.11Z' => 'B', '58.21Z' => 'B',
            '73.11Z' => 'C', '62.03Z' => 'C',
        ],
    ];

    /**
     * Programs whose students also apply to the IT department of organizations outside IT: town halls, hospitals,
     * schools, companies of 20 employees or more. An infrastructure and network internship fits there, a
     * development one rarely does.
     */
    public const SEARCHES_IT_DEPARTMENTS = ['BTS SIO option SISR'];

    public function run(): void
    {
        foreach (self::NAF_CODES as $code => $label) {
            NafCode::updateOrCreate(['code' => $code], ['label' => $label]);
        }

        foreach (self::PROGRAMS as $name => $codes) {
            $program = Program::updateOrCreate(['name' => $name], [
                'searches_it_departments' => in_array($name, self::SEARCHES_IT_DEPARTMENTS, true),
            ]);
            $program->nafCodes()->sync(
                collect($codes)->mapWithKeys(fn ($priority, $code) => [$code => ['priority' => $priority]])->all()
            );
        }
    }
}
