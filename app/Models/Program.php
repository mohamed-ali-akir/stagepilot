<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A study program (BTS SIO SLAM, BTS SIO SISR...). It decides which kinds of companies are targeted.
 *
 * @property bool $searches_it_departments also looks for the IT department of organizations outside IT (SISR)
 */
#[Fillable(['name', 'searches_it_departments'])]
class Program extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['searches_it_departments' => 'boolean'];
    }

    /**
     * NAF codes targeted by this program, with a priority A (best fit) to C.
     *
     * @return BelongsToMany<NafCode, $this, NafCodeProgram, 'pivot'>
     */
    public function nafCodes(): BelongsToMany
    {
        return $this->belongsToMany(NafCode::class, 'naf_code_program', 'program_id', 'naf_code')
            ->using(NafCodeProgram::class)->withPivot('priority');
    }

    /**
     * Whether an application to this company is addressed to its IT department: the program looks for them
     * and the company's activity is not one the program targets (a town hall, a hospital, a factory...).
     */
    public function targetsItDepartmentOf(Company $company): bool
    {
        return $this->searches_it_departments && ! $this->nafCodes->contains('code', $company->naf_code);
    }

    /** @return HasMany<Profile, $this> */
    public function profiles(): HasMany
    {
        return $this->hasMany(Profile::class);
    }
}
