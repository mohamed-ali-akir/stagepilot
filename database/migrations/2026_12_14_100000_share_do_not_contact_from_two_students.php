<?php

use App\Enums\ApplicationStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * « Ne pas contacter » now blocks a company for every student only once two students chose it (SP-11). The
 * companies blocked before by a single student are recomputed with the same rule as Company::refreshBlocked().
 */
return new class extends Migration
{
    public function up(): void
    {
        $reports = DB::table('job_applications')
            ->where('status', ApplicationStatus::DoNotContact->value)
            ->groupBy('company_siren')
            ->selectRaw('company_siren, count(distinct user_id) as students')
            ->pluck('students', 'company_siren');
        $threshold = config()->integer('stagepilot.do_not_contact_reports');

        DB::transaction(function () use ($reports, $threshold) {
            DB::table('companies')->where('blocked', true)->orderBy('siren')->pluck('siren')
                ->reject(fn ($siren) => ($reports[$siren] ?? 0) >= $threshold)
                ->chunk(500)
                ->each(fn ($sirens) => DB::table('companies')->whereIn('siren', $sirens->all())->update(['blocked' => false]));
            $reports->filter(fn ($students) => $students >= $threshold)->keys()->chunk(500)
                ->each(fn ($sirens) => DB::table('companies')->whereIn('siren', $sirens->all())->update(['blocked' => true]));
        });
    }

    /** Which companies one student alone had blocked is not kept anywhere: nothing to put back. */
    public function down(): void {}
};
