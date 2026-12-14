<?php

namespace App\Services;

use App\Models\HouseholdManagement\HouseholdStatus;
use App\Models\ResidentManagement\Demographic\ResidentStatus;
use App\Models\ResidentManagement\Sociocivic\SoloParentStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Solo parent candidates for the Solo Parent certificate. The deployment has
 * no Flags page or resident verification, so this is the only flag kept.
 * Candidates are computed from the current data on every read.
 */
class ResidentFlagService
{
    public const SOLO_PARENT_CANDIDATE = 'solo_parent_candidate';

    public const TYPES = [
        self::SOLO_PARENT_CANDIDATE => [
            'label' => 'Verify for solo parent eligibility',
            'description' => 'Single, widowed, separated, or divorced household heads with children under 22 and no spouse in the household.',
        ],
    ];

    /** A solo parent's child is below 22 years old (RA 11861). */
    public const SOLO_PARENT_CHILD_MAX_AGE = 21;

    private const SOLO_PARENT_MARITAL_STATUSES = ['single', 'widowed', 'separated', 'divorced'];

    private const CHILD_RELATIONSHIPS = ['son', 'daughter', 'stepson', 'stepdaughter'];

    public function isSoloParentCandidate(int $residentId): bool
    {
        return in_array($residentId, $this->residentIds(self::SOLO_PARENT_CANDIDATE), true);
    }

    /**
     * Resident ids with the flag, most recently registered first.
     *
     * @return list<int>
     */
    public function residentIds(string $type): array
    {
        $query = $type === self::SOLO_PARENT_CANDIDATE ? $this->soloParentQuery() : null;

        if ($query === null) {
            return [];
        }

        return $query
            ->orderByDesc('resident.resident_id')
            ->pluck('resident.resident_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function activeResidents(): Builder
    {
        return DB::table('resident')
            ->where('resident.resident_status_id', ResidentStatus::ACTIVE);
    }

    /**
     * Household heads who may be solo parents. Only a flag: staff confirm
     * eligibility, and registered solo parents are not flagged again.
     */
    private function soloParentQuery(): ?Builder
    {
        $maritalIds = $this->lookupIds('marital_status', 'marital_status_id', 'marital_status', self::SOLO_PARENT_MARITAL_STATUSES);
        $childIds = $this->lookupIds('relationship_to_hh', 'relationship_to_hh_id', 'relationship_to_hh', self::CHILD_RELATIONSHIPS);
        $spouseIds = $this->lookupIds('relationship_to_hh', 'relationship_to_hh_id', 'relationship_to_hh', ['spouse']);

        if ($maritalIds === [] || $childIds === []) {
            return null;
        }

        $childBornAfter = now()->subYears(self::SOLO_PARENT_CHILD_MAX_AGE + 1)->toDateString();

        return $this->activeResidents()
            ->join('household', 'household.head_resident_id', '=', 'resident.resident_id')
            ->where('household.household_status_id', HouseholdStatus::ACTIVE)
            ->whereIn('resident.marital_status_id', $maritalIds)
            ->whereExists(function (Builder $sub) use ($childIds, $childBornAfter): void {
                $sub->from('resident as child')
                    ->whereColumn('child.household_id', 'household.household_id')
                    ->where('child.resident_status_id', ResidentStatus::ACTIVE)
                    ->whereIn('child.relationship_to_hh_id', $childIds)
                    ->where(function (Builder $age) use ($childBornAfter): void {
                        $age->whereNull('child.date_of_birth')
                            ->orWhereDate('child.date_of_birth', '>', $childBornAfter);
                    });
            })
            ->when($spouseIds !== [], fn (Builder $query) => $query->whereNotExists(function (Builder $sub) use ($spouseIds): void {
                $sub->from('resident as spouse')
                    ->whereColumn('spouse.household_id', 'household.household_id')
                    ->where('spouse.resident_status_id', ResidentStatus::ACTIVE)
                    ->whereIn('spouse.relationship_to_hh_id', $spouseIds);
            }))
            ->whereNotExists(function (Builder $sub): void {
                $sub->from('sociocivic')
                    ->whereColumn('sociocivic.resident_id', 'resident.resident_id')
                    ->where('sociocivic.solo_parent_status_id', SoloParentStatus::REGISTERED_SOLO_PARENT);
            });
    }

    /**
     * @param  list<string>  $labels
     * @return list<int>
     */
    private function lookupIds(string $table, string $idColumn, string $labelColumn, array $labels): array
    {
        return DB::table($table)
            ->whereIn(DB::raw('LOWER(TRIM('.$labelColumn.'))'), $labels)
            ->pluck($idColumn)
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
