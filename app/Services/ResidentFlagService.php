<?php

namespace App\Services;

use App\Models\HouseholdManagement\HouseholdStatus;
use App\Models\Logs\Action;
use App\Models\ResidentManagement\Demographic\Resident;
use App\Models\ResidentManagement\Demographic\ResidentStatus;
use App\Models\ResidentManagement\Sociocivic\SoloParentStatus;
use App\Models\UserManagement\User;
use App\Repositories\Interfaces\Logs\AuditLogRepositoryInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records that need a staff member's attention. Flags are computed from the
 * current data on every read, so saving or fixing a record adds or clears a
 * resident's flag right away. Only snoozes are stored.
 */
class ResidentFlagService
{
    public const PENDING_VERIFICATION = 'pending_verification';

    public const MISSING_MIGRATION = 'missing_migration';

    public const MISSING_ECONOMIC = 'missing_economic';

    public const SOLO_PARENT_CANDIDATE = 'solo_parent_candidate';

    /** Ordered most important first; certificate blockers come before candidates. */
    public const TYPES = [
        self::PENDING_VERIFICATION => [
            'label' => 'Pending verification',
            'description' => 'New residents waiting for an encoder to confirm their verifier.',
        ],
        self::MISSING_MIGRATION => [
            'label' => 'Missing migration info',
            'description' => 'Needed before issuing a Certificate of Residency, Barangay Clearance, or First Time Job Seeker certificate.',
        ],
        self::MISSING_ECONOMIC => [
            'label' => 'Missing economic info',
            'description' => 'Residents 15 and older. Needed before issuing a Low Income certificate.',
        ],
        self::SOLO_PARENT_CANDIDATE => [
            'label' => 'Verify for solo parent eligibility',
            'description' => 'Single, widowed, separated, or divorced household heads with children under 22 and no spouse in the household.',
        ],
    ];

    public const SNOOZE_DAYS = [7, 30, 90];

    /** A solo parent's child is below 22 years old (RA 11861). */
    public const SOLO_PARENT_CHILD_MAX_AGE = 21;

    public const ECONOMIC_MIN_AGE = 15;

    private const SOLO_PARENT_MARITAL_STATUSES = ['single', 'widowed', 'separated', 'divorced'];

    private const CHILD_RELATIONSHIPS = ['son', 'daughter', 'stepson', 'stepdaughter'];

    public function __construct(
        protected AuditLogRepositoryInterface $auditLogRepository,
    ) {}

    /**
     * Counts per flag, without snoozed flags.
     *
     * @return list<array{type: string, label: string, description: string, count: int}>
     */
    public function summary(): array
    {
        $snoozed = $this->activeSnoozes();
        $summary = [];

        foreach (self::TYPES as $type => $meta) {
            $ids = array_filter(
                $this->residentIds($type),
                fn (int $id): bool => ! isset($snoozed[$type.':'.$id]),
            );

            $summary[] = [
                'type' => $type,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'count' => count($ids),
            ];
        }

        return $summary;
    }

    /**
     * One page of flagged residents: most important flag first, then the most
     * recently registered residents.
     *
     * @return array{items: list<array<string, mixed>>, total: int, per_page: int, current_page: int, last_page: int, types: list<array<string, mixed>>}
     */
    public function list(?string $type, int $page = 1, int $perPage = 20, ?string $search = null, bool $snoozedOnly = false): array
    {
        if ($type !== null && ! array_key_exists($type, self::TYPES)) {
            throw ValidationException::withMessages(['type' => 'Unknown flag type.']);
        }

        $snoozed = $this->activeSnoozes();
        $entries = [];

        foreach ($type === null ? array_keys(self::TYPES) : [$type] as $flagType) {
            foreach ($this->residentIds($flagType) as $residentId) {
                $isSnoozed = isset($snoozed[$flagType.':'.$residentId]);

                if ($isSnoozed !== $snoozedOnly) {
                    continue;
                }

                $entries[] = [
                    'type' => $flagType,
                    'resident_id' => $residentId,
                    'snoozed_until' => $snoozed[$flagType.':'.$residentId] ?? null,
                ];
            }
        }

        $search = $search !== null ? mb_strtolower(trim($search)) : '';
        $names = $this->residentNames(array_values(array_unique(array_column($entries, 'resident_id'))));

        if ($search !== '') {
            $entries = array_values(array_filter(
                $entries,
                fn (array $entry): bool => str_contains(mb_strtolower($names[$entry['resident_id']]['name'] ?? ''), $search),
            ));
        }

        $perPage = max(1, min(100, $perPage));
        $total = count($entries);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $lastPage));
        $slice = array_slice($entries, ($page - 1) * $perPage, $perPage);
        $details = $this->details($slice);

        $items = array_map(function (array $entry) use ($names, $details): array {
            $row = $names[$entry['resident_id']] ?? ['name' => 'Resident #'.$entry['resident_id'], 'household_id' => null, 'address' => ''];

            return [
                'type' => $entry['type'],
                'label' => self::TYPES[$entry['type']]['label'],
                'resident_id' => $entry['resident_id'],
                'name' => $row['name'],
                'household_id' => $row['household_id'],
                'address' => $row['address'],
                'detail' => $details[$entry['type'].':'.$entry['resident_id']] ?? '',
                'snoozed_until' => $entry['snoozed_until'],
            ];
        }, $slice);

        return [
            'items' => $items,
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => $lastPage,
            'types' => $this->summary(),
        ];
    }

    public function snooze(User $user, int $residentId, string $type, int $days): string
    {
        $this->assertType($type);

        if (! in_array($days, self::SNOOZE_DAYS, true)) {
            throw ValidationException::withMessages(['days' => 'Choose 7, 30, or 90 days.']);
        }

        if (! in_array($residentId, $this->residentIds($type), true)) {
            throw ValidationException::withMessages(['resident_id' => 'This resident does not have that flag.']);
        }

        $until = now()->startOfDay()->addDays($days)->toDateString();

        DB::table('resident_flag_snooze')->updateOrInsert(
            ['resident_id' => $residentId, 'flag_type' => $type],
            ['snoozed_until' => $until, 'snoozed_by_user_id' => $user->user_id, 'created_at' => now()],
        );

        $this->auditLogRepository->log(
            performedByUserId: $user->user_id,
            actionId: Action::UPDATE,
            recordId: $residentId,
            description: 'Snoozed flag: '.self::TYPES[$type]['label'],
            oldValue: null,
            newValue: 'until '.$until,
            target: 'flag',
            entity: 'resident',
        );

        return $until;
    }

    public function unsnooze(User $user, int $residentId, string $type): void
    {
        $this->assertType($type);

        $deleted = DB::table('resident_flag_snooze')
            ->where('resident_id', $residentId)
            ->where('flag_type', $type)
            ->delete();

        if ($deleted > 0) {
            $this->auditLogRepository->log(
                performedByUserId: $user->user_id,
                actionId: Action::UPDATE,
                recordId: $residentId,
                description: 'Restored flag: '.self::TYPES[$type]['label'],
                oldValue: 'snoozed',
                newValue: 'active',
                target: 'flag',
                entity: 'resident',
            );
        }
    }

    /**
     * Flag types a resident currently has (snoozed or not).
     *
     * @return list<string>
     */
    public function flagsFor(int $residentId): array
    {
        $flags = [];

        foreach (array_keys(self::TYPES) as $type) {
            if (in_array($residentId, $this->residentIds($type), true)) {
                $flags[] = $type;
            }
        }

        return $flags;
    }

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
        $query = match ($type) {
            self::PENDING_VERIFICATION => $this->activeResidents()
                ->where('resident.verification_status', Resident::FOR_VERIFICATION),
            self::MISSING_MIGRATION => $this->activeResidents()
                ->whereNotExists(fn (Builder $sub) => $sub->from('migration')->whereColumn('migration.resident_id', 'resident.resident_id')),
            self::MISSING_ECONOMIC => $this->activeResidents()
                ->whereNotNull('resident.date_of_birth')
                ->whereDate('resident.date_of_birth', '<=', now()->subYears(self::ECONOMIC_MIN_AGE)->toDateString())
                ->whereNotExists(fn (Builder $sub) => $sub->from('economic')->whereColumn('economic.resident_id', 'resident.resident_id')),
            self::SOLO_PARENT_CANDIDATE => $this->soloParentQuery(),
            default => null,
        };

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
     * @return array<string, string> "type:resident_id" => snoozed until (Y-m-d)
     */
    private function activeSnoozes(): array
    {
        $today = Carbon::today()->toDateString();
        $snoozes = [];

        foreach (DB::table('resident_flag_snooze')->where('snoozed_until', '>', $today)->get() as $row) {
            $snoozes[$row->flag_type.':'.(int) $row->resident_id] = substr((string) $row->snoozed_until, 0, 10);
        }

        return $snoozes;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{name: string, household_id: ?int, address: string}>
     */
    private function residentNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            $found = DB::table('resident')
                ->leftJoin('household', 'household.household_id', '=', 'resident.household_id')
                ->leftJoin('street', 'street.street_id', '=', 'household.street_id')
                ->whereIn('resident.resident_id', $chunk)
                ->get([
                    'resident.resident_id',
                    'resident.last_name',
                    'resident.first_name',
                    'resident.middle_name',
                    'resident.household_id',
                    'household.house_number',
                    'street.street_name',
                ]);

            foreach ($found as $row) {
                $given = trim(implode(' ', array_filter([(string) $row->first_name, (string) ($row->middle_name ?? '')])));
                $rows[(int) $row->resident_id] = [
                    'name' => $given === '' ? (string) $row->last_name : $row->last_name.', '.$given,
                    'household_id' => $row->household_id !== null ? (int) $row->household_id : null,
                    'address' => trim(implode(' ', array_filter([(string) ($row->house_number ?? ''), (string) ($row->street_name ?? '')]))),
                ];
            }
        }

        return $rows;
    }

    /**
     * A short explanation for each listed flag.
     *
     * @param  list<array{type: string, resident_id: int}>  $entries
     * @return array<string, string>
     */
    private function details(array $entries): array
    {
        $details = [];

        foreach ($entries as $entry) {
            $key = $entry['type'].':'.$entry['resident_id'];

            $details[$key] = match ($entry['type']) {
                self::PENDING_VERIFICATION => 'Confirm the verifier and ID, then mark as verified.',
                self::MISSING_MIGRATION => 'Add the migration record.',
                self::MISSING_ECONOMIC => 'Add the economic record.',
                self::SOLO_PARENT_CANDIDATE => 'Head with children and no spouse in the household. Verify before recording solo parent status.',
                default => '',
            };
        }

        return $details;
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

    private function assertType(string $type): void
    {
        if (! array_key_exists($type, self::TYPES)) {
            throw ValidationException::withMessages(['flag_type' => 'Unknown flag type.']);
        }
    }
}
