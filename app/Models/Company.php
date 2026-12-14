<?php

namespace App\Models;

use App\Enums\ApplicationStatus;
use Carbon\CarbonImmutable;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Shared catalog: one row per SIREN, reused by every student (a website or email found once serves everyone).
 *
 * @property float|null $latitude
 * @property float|null $longitude
 * @property bool $website_searched
 * @property bool $email_searched
 * @property bool $blocked
 * @property CarbonImmutable|null $verified_at
 * @property int|null $sent_this_month_count only when loaded with withCount (ApplicationSender::dueTasks)
 */
#[Table(key: 'siren', keyType: 'string', incrementing: false)]
#[Fillable([
    'siren', 'name', 'naf_code', 'activity', 'headcount', 'address', 'postal_code', 'city', 'latitude',
    'longitude', 'website', 'website_proof', 'website_searched', 'email', 'email_note', 'email_searched',
    'phone', 'blocked', 'verified_at',
])]
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory;

    /** Business rule 3: at most this many applications per company per month, all students together. */
    public const MONTHLY_APPLICATION_LIMIT = 2;

    /** Text columns (255 characters) filled from public directories and websites: cut if longer. */
    private const TEXT_COLUMNS = ['name', 'activity', 'headcount', 'address', 'city', 'website_proof', 'email_note', 'phone'];

    /** An address cut in the middle would be wrong: if longer than its column, it is not kept. */
    private const ADDRESS_COLUMNS = ['website', 'email'];

    protected static function booted(): void
    {
        // the values come from outside (directory, websites): never longer than their column, which MariaDB refuses
        static::saving(function (Company $company): void {
            foreach ([...self::TEXT_COLUMNS, ...self::ADDRESS_COLUMNS] as $column) {
                $value = $company->getAttribute($column);
                if (is_string($value) && mb_strlen($value) > 255) {
                    $company->setAttribute($column, in_array($column, self::ADDRESS_COLUMNS, true) ? null : mb_substr($value, 0, 255));
                }
            }
        });
    }

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'website_searched' => 'boolean',
            'email_searched' => 'boolean',
            'blocked' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    /**
     * « Ne pas contacter » stops the emails of the student who chose it (their application leaves the queue); the
     * company is blocked for every student only once `do_not_contact_reports` students chose it or got an invalid
     * address, so one student cannot take companies away from the others. Recomputed after every change.
     */
    public function refreshBlocked(): void
    {
        $students = JobApplication::where('company_siren', $this->siren)
            ->where('status', ApplicationStatus::DoNotContact)
            ->distinct()
            ->count('user_id');

        $this->update(['blocked' => $students >= config()->integer('stagepilot.do_not_contact_reports')]);
    }

    /** @return HasMany<JobApplication, $this> */
    public function jobApplications(): HasMany
    {
        return $this->hasMany(JobApplication::class, 'company_siren', 'siren');
    }

    public function applicationsSentThisMonth(): int
    {
        return $this->jobApplications()->where('sent_at', '>=', now()->subMonth())->count();
    }
}
