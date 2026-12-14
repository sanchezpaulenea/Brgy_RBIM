<?php

namespace App\Services\ResidentManagement\Demographic;

use App\Models\HouseholdManagement\Household;
use App\Models\HouseholdManagement\HouseholdStatus;
use App\Models\Logs\Action;
use App\Models\ResidentManagement\Demographic\Resident;
use App\Models\ResidentManagement\Demographic\RelationshipToHouseholdHead;
use App\Models\ResidentManagement\Demographic\ResidentStatus;
use App\Models\UserManagement\User;
use App\Repositories\Interfaces\HouseholdManagement\HouseholdRepositoryInterface;
use App\Repositories\Interfaces\Logs\AuditLogRepositoryInterface;
use App\Repositories\Interfaces\ResidentManagement\Demographic\ResidentRepositoryInterface;
use App\Services\HouseholdManagement\HouseholdServices;
use App\Services\ResidentManagement\Ctc\CtcService;
use App\Services\ResidentManagement\Economic\EconomicService;
use App\Services\ResidentManagement\Education\EducationService;
use App\Services\ResidentManagement\Health\HealthService;
use App\Services\ResidentManagement\Health\InfantHealthService;
use App\Services\ResidentManagement\Health\WomenHealthService;
use App\Services\ResidentManagement\Migration\MigrationService;
use App\Services\ResidentManagement\Skill\SkillService;
use App\Services\ResidentManagement\Sociocivic\SociocivicService;
use App\Support\IdenticalWriteLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ResidentServices
{
    public function __construct(
        protected ResidentRepositoryInterface $residentRepository,
        protected HouseholdRepositoryInterface $householdRepository,
        protected HouseholdServices $householdService,
        protected AuditLogRepositoryInterface $auditLogRepository,
        protected EducationService $educationService,
        protected EconomicService $economicService,
        protected InfantHealthService $infantHealthService,
        protected HealthService $healthService,
        protected WomenHealthService $womenHealthService,
        protected SociocivicService $sociocivicService,
        protected MigrationService $migrationService,
        protected CtcService $ctcService,
        protected SkillService $skillService,
        protected ResidentVerificationService $verificationService,
    ) {}

    /**
     * @param  array{
     *     search?: string,
     *     household_id?: int,
     *     sex_id?: int,
     *     resident_type_id?: int,
     *     resident_status_id?: int,
     *     age_min?: int,
     *     age_max?: int
     * }  $filters
     * @return array<int, array<string, mixed>>
     */
    public function listResidents(array $filters = []): array
    {
        return $this->residentRepository
            ->list($filters)
            ->map(fn (Resident $resident) => $this->formatRecord($resident))
            ->all();
    }

    /**
     * One page of residents, after the same filters as listResidents().
     * Completeness and age are computed only for the rows on this page.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     items: array<int, array<string, mixed>>,
     *     total: int,
     *     per_page: int,
     *     current_page: int,
     *     last_page: int
     * }
     */
    public function paginateResidents(array $filters, int $perPage, int $page, bool $namesOnly = false): array
    {
        $paginator = $namesOnly
            ? $this->residentRepository->paginateNames($filters, $perPage, $page)
            : $this->residentRepository->paginate($filters, $perPage, $page);

        $items = collect($paginator->items())
            ->map(fn (Resident $resident) => $namesOnly
                ? $this->formatName($resident)
                : $this->formatRecord($resident))
            ->values()
            ->all();

        return [
            'items' => $items,
            'total' => $paginator->total(),
            'per_page' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function listResidentNames(array $filters = []): array
    {
        return $this->residentRepository
            ->listNames($filters)
            ->map(fn (Resident $resident) => $this->formatName($resident))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function getResident(Resident $resident): array
    {
        $fresh = $this->residentRepository->findById($resident->resident_id);

        return $this->formatRecord($fresh ?? $resident, includeSubRecords: true);
    }

    /**
     * Register an additional resident into an existing household.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createResident(User $performedBy, array $data): array
    {
        $household = $this->requireHousehold((int) $data['household_id']);

        $data['clan_id'] = $data['clan_id'] ?? $household->clan_id;
        $data['resident_status_id'] = $data['resident_status_id'] ?? ResidentStatus::ACTIVE;
        $data = $this->nullBlankDemographicLookups($data);

        $confirmDuplicate = ! empty($data['confirm_duplicate']);
        unset($data['confirm_duplicate']);

        return IdenticalWriteLock::acquire($this->householdMemberLock($household, $data), function () use ($performedBy, $data, $household, $confirmDuplicate) {
            return IdenticalWriteLock::acquire(IdenticalWriteLock::resident($data), function () use ($performedBy, $data, $household, $confirmDuplicate) {
                return DB::transaction(function () use ($performedBy, $data, $household, $confirmDuplicate) {
                    $this->assertNotAlreadyRegistered($household, $data, $confirmDuplicate);

                    $resident = $this->residentRepository->create($data);

                    $this->auditLogRepository->log(
                        performedByUserId: $performedBy->user_id,
                        actionId: Action::CREATE,
                        recordId: $resident->resident_id,
                        description: 'Create resident',
                        oldValue: null,
                        newValue: $this->fullName($resident),
                        target: 'record',
                        entity: 'resident',
                    );

                    return $this->formatRecord($resident);
                });
            });
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateResident(User $performedBy, Resident $resident, array $data): array
    {
        $this->assertHouseholdMoveAllowed($resident, $data);

        $newHeadResidentId = array_key_exists('new_head_resident_id', $data)
            ? $data['new_head_resident_id']
            : null;
        $formerHeadRelationshipId = array_key_exists('former_head_relationship_to_hh_id', $data)
            ? $data['former_head_relationship_to_hh_id']
            : null;

        $supportingDocumentId = isset($data['new_head_supporting_document_id']) ? (int) $data['new_head_supporting_document_id'] : null;

        unset($data['new_head_resident_id'], $data['former_head_relationship_to_hh_id'], $data['new_head_supporting_document_id']);
        $data = $this->nullBlankDemographicLookups($data);

        $previous = $this->residentAuditSnapshot($resident);

        return DB::transaction(function () use (
            $performedBy,
            $resident,
            $data,
            $previous,
            $newHeadResidentId,
            $formerHeadRelationshipId,
            $supportingDocumentId,
        ) {
            $previousStatusId = (int) $resident->resident_status_id;
            $requiresHeadReplacement = $this->requiresHouseholdHeadReplacement($resident, $data);
            $householdToDeactivate = $this->householdToDeactivate($resident, $data);

            if ($requiresHeadReplacement) {
                $formerHeadRelationshipId ??= $this->inferredFormerHeadRelationship($resident, $data, $newHeadResidentId);

                if ($newHeadResidentId === null || $formerHeadRelationshipId === null) {
                    throw ValidationException::withMessages([
                        'new_head_resident_id' => [
                            'Select a new household head from the household members before changing this resident\'s status.',
                        ],
                    ]);
                }

                $data['relationship_to_hh_id'] = (int) $formerHeadRelationshipId;
            }

            $updated = $this->residentRepository->update($resident, $data);

            if ($requiresHeadReplacement) {
                $this->householdService->reassignHead(
                    $performedBy,
                    $updated,
                    (int) $newHeadResidentId,
                    (int) $formerHeadRelationshipId,
                    $supportingDocumentId,
                );
            }

            if ($householdToDeactivate !== null) {
                $this->householdService->updateHousehold($performedBy, $householdToDeactivate, [
                    'household_status_id' => HouseholdStatus::INACTIVE,
                ]);
            }

            $this->reactivateHouseholdOf($performedBy, $updated, $previousStatusId);

            $this->logResidentFieldChanges($performedBy, $updated, $previous);

            return $this->formatRecord($updated);
        });
    }

    /**
     * A deceased head's relationship to the new head is not asked: it is
     * the inverse of the new head's relationship to the former head.
     *
     * @param  array<string, mixed>  $data
     */
    private function inferredFormerHeadRelationship(Resident $formerHead, array $data, mixed $newHeadResidentId): ?int
    {
        if ((int) ($data['resident_status_id'] ?? 0) !== ResidentStatus::DECEASED || ! is_numeric($newHeadResidentId)) {
            return null;
        }

        $newHead = Resident::query()->find((int) $newHeadResidentId);

        if (! $newHead instanceof Resident) {
            return null;
        }

        $formerHead->loadMissing('sex');

        return RelationshipToHouseholdHead::inverseOf((int) $newHead->relationship_to_hh_id, $formerHead->sex?->sex);
    }

    /**
     * A household with an active member cannot stay Inactive or Archived:
     * when a resident returns to Active (for example a solo head marked
     * Deceased by mistake), their household is made Active again.
     */
    private function reactivateHouseholdOf(User $performedBy, Resident $resident, int $previousStatusId): void
    {
        if ((int) $resident->resident_status_id !== ResidentStatus::ACTIVE || $previousStatusId === ResidentStatus::ACTIVE) {
            return;
        }

        $household = Household::query()->find((int) $resident->household_id);

        if ($household instanceof Household && (int) $household->household_status_id !== HouseholdStatus::ACTIVE) {
            $this->householdService->updateHousehold($performedBy, $household, [
                'household_status_id' => HouseholdStatus::ACTIVE,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function formatRecord(Resident $resident, bool $includeSubRecords = false): array
    {
        $resident->loadMissing([
            'household',
            'clan',
            'sex',
            'nationality',
            'religion',
            'ethnicity',
            'maritalStatus',
            'migration.residentType',
            'status',
            'relationshipToHouseholdHead',
        ]);

        $applicableSections = $resident->applicableSections();

        $payload = [
            'resident_id' => $resident->resident_id,
            'last_name' => $resident->last_name,
            'first_name' => $resident->first_name,
            'middle_name' => $resident->middle_name,
            'suffix' => $resident->suffix,
            'full_name' => $this->fullName($resident),
            'relationship_to_hh_id' => $resident->relationship_to_hh_id,
            'relationship_to_hh' => $resident->relationshipToHouseholdHead?->relationship_to_hh,
            'sex_id' => $resident->sex_id,
            'sex' => $resident->sex?->sex,
            'date_of_birth' => $resident->date_of_birth?->format('Y-m-d'),
            'age' => $resident->age(),
            'age_in_months' => $resident->ageInMonths(),
            'birth_city_municipality' => $resident->birthPlace()['birth_city_municipality'],
            'birth_city_municipality_id' => $resident->birth_city_municipality_id,
            'birth_barangay' => $resident->birthPlace()['birth_barangay'],
            'birth_barangay_id' => $resident->birthPlace()['birth_barangay_id'],
            'birth_province' => $resident->birthPlace()['birth_province'],
            'birth_province_id' => $resident->birth_province_id,
            'birth_country' => $resident->birthPlace()['birth_country'],
            'birth_country_id' => $resident->birth_country_id,
            'nationality_id' => $resident->nationality_id,
            'nationality' => $resident->nationality?->nationality,
            'religion_id' => $resident->religion_id,
            'religion' => $resident->religion?->religion,
            'ethnicity_id' => $resident->ethnicity_id,
            'ethnicity' => $resident->ethnicity?->ethnicity,
            'marital_status_id' => $resident->marital_status_id,
            'marital_status' => $resident->maritalStatus?->marital_status,
            'resident_type_id' => $resident->migration?->resident_type_id,
            'resident_type' => $resident->migration?->residentType?->resident_type,
            'clan_id' => $resident->clan_id,
            'clan_name' => $resident->clan?->clan_name,
            'resident_status_id' => $resident->resident_status_id,
            'resident_status' => $resident->status?->resident_status,
            'household_id' => $resident->household_id,
            'is_household_head' => (int) ($resident->household?->head_resident_id ?? 0) === (int) $resident->resident_id,
            'applicable_sections' => $applicableSections,
            'profiling_completeness' => $resident->profilingCompleteness($applicableSections),
            'verification_status' => $resident->getAttribute('verification_status') ?? Resident::VERIFIED,
            'is_verified' => $resident->isVerified(),
        ];

        if ($includeSubRecords) {
            $payload['verification'] = $this->verificationService->format($resident);
            $payload['education'] = $resident->education
                ? $this->educationService->formatRecord($resident->education)
                : null;
            $payload['economic'] = $resident->economic
                ? $this->economicService->formatRecord($resident->economic)
                : null;
            $payload['infant_health'] = $resident->infantHealth
                ? $this->infantHealthService->formatRecord($resident->infantHealth)
                : null;
            $payload['health'] = $resident->health
                ? $this->healthService->formatRecord($resident->health)
                : null;
            $payload['women_health'] = $resident->health?->womenHealth
                ? $this->womenHealthService->formatRecord($resident->health->womenHealth)
                : null;
            $payload['sociocivic'] = $resident->sociocivic
                ? $this->sociocivicService->formatRecord($resident->sociocivic)
                : null;
            $payload['migration'] = $resident->migration
                ? $this->migrationService->formatRecord($resident->migration)
                : null;
            $payload['ctc'] = $resident->communityTaxCert
                ? $this->ctcService->formatRecord($resident->communityTaxCert)
                : null;
            $payload['skills'] = $resident->skillsDevelopment
                ? $this->skillService->formatRecord($resident->skillsDevelopment)
                : null;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertHouseholdMoveAllowed(Resident $resident, array $data): void
    {
        if (! array_key_exists('household_id', $data)) {
            return;
        }

        $newHouseholdId = (int) $data['household_id'];

        if ($newHouseholdId === (int) $resident->household_id) {
            return;
        }

        $resident->loadMissing('household');

        if ($resident->household?->head_resident_id === $resident->resident_id) {
            throw ValidationException::withMessages([
                'household_id' => ['The household head cannot be moved to another household on this update.'],
            ]);
        }

        $this->requireHousehold($newHouseholdId);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function requiresHouseholdHeadReplacement(Resident $resident, array $data): bool
    {
        $resident->loadMissing('household');

        $household = $resident->household;

        if ($household === null) {
            return false;
        }

        if ((int) $household->head_resident_id !== (int) $resident->resident_id) {
            return false;
        }

        if ((int) $household->household_status_id !== HouseholdStatus::ACTIVE) {
            return false;
        }

        $statusId = (int) ($data['resident_status_id'] ?? $resident->resident_status_id);

        if (! ResidentStatus::requiresHouseholdHeadReplacement($statusId)) {
            return false;
        }

        return ! $this->isSoloHeadDeparture($resident, $statusId);
    }

    /**
     * A solo-living resident has nobody to hand the household over to, so Moved
     * Out, Deceased, and Archive are saved without assigning a new head.
     */
    private function isSoloHeadDeparture(Resident $resident, int $statusId): bool
    {
        if (! ResidentStatus::requiresHouseholdHeadReplacement($statusId)) {
            return false;
        }

        return $this->residentRepository->countByHousehold((int) $resident->household_id) === 1;
    }

    /**
     * household.head_resident_id cannot be cleared, so a household whose only
     * resident has just left active status is marked inactive instead.
     *
     * @param  array<string, mixed>  $data
     */
    private function householdToDeactivate(Resident $resident, array $data): ?Household
    {
        if (! array_key_exists('resident_status_id', $data)) {
            return null;
        }

        if (ResidentStatus::requiresHouseholdHeadReplacement((int) $resident->resident_status_id)) {
            return null;
        }

        if (! $this->isSoloHeadDeparture($resident, (int) $data['resident_status_id'])) {
            return null;
        }

        $resident->loadMissing('household');

        $household = $resident->household;

        if ($household === null || (int) $household->household_status_id !== HouseholdStatus::ACTIVE) {
            return null;
        }

        return $household;
    }

    private function requireHousehold(int $householdId): Household
    {
        $household = $this->householdRepository->findById($householdId);

        if ($household === null) {
            throw ValidationException::withMessages([
                'household_id' => ['The selected household does not exist.'],
            ]);
        }

        return $household;
    }

    /**
     * Two accounts can submit the same member before either row exists. The
     * caller holds a named lock taken before this transaction, so this check
     * sees a resident the other account just saved.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertNotAlreadyRegistered(Household $household, array $data, bool $confirmDuplicate): void
    {
        DB::table('household')
            ->where('household_id', $household->household_id)
            ->lockForUpdate()
            ->first();

        $inHousehold = Resident::query()
            ->where('household_id', $household->household_id)
            ->whereRaw('LOWER(last_name) = ?', [mb_strtolower(trim((string) ($data['last_name'] ?? '')))])
            ->whereRaw('LOWER(first_name) = ?', [mb_strtolower(trim((string) ($data['first_name'] ?? '')))])
            ->whereDate('date_of_birth', substr((string) ($data['date_of_birth'] ?? ''), 0, 10))
            ->exists();

        if ($inHousehold) {
            throw ValidationException::withMessages([
                'last_name' => ['This resident is already registered in this household.'],
            ]);
        }

        if ($confirmDuplicate) {
            return;
        }

        $samePerson = $this->residentRepository->findMatchingIdentity(
            (string) ($data['last_name'] ?? ''),
            (string) ($data['first_name'] ?? ''),
            isset($data['middle_name']) ? (string) $data['middle_name'] : null,
            isset($data['suffix']) ? (string) $data['suffix'] : null,
            (string) ($data['date_of_birth'] ?? ''),
        );

        if ($samePerson !== null) {
            throw ValidationException::withMessages([
                'last_name' => ['This resident is already registered.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function householdMemberLock(Household $household, array $data): string
    {
        return implode('|', [
            'household-member',
            (string) $household->household_id,
            mb_strtolower(trim((string) ($data['last_name'] ?? ''))),
            mb_strtolower(trim((string) ($data['first_name'] ?? ''))),
            substr((string) ($data['date_of_birth'] ?? ''), 0, 10),
        ]);
    }

    /**
     * @return array<string, string>
     */
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function nullBlankDemographicLookups(array $data): array
    {
        foreach (['nationality_id', 'religion_id', 'ethnicity_id'] as $field) {
            if (array_key_exists($field, $data) && ($data[$field] === '' || $data[$field] === null)) {
                $data[$field] = null;
            }
        }

        return $data;
    }

    private function residentAuditSnapshot(Resident $resident): array
    {
        $resident->loadMissing([
            'relationshipToHouseholdHead',
            'sex',
            'nationality',
            'religion',
            'ethnicity',
            'maritalStatus',
            'migration.residentType',
            'clan',
            'status',
        ]);

        return [
            'name' => $this->fullName($resident),
            'relationship' => (string) ($resident->relationshipToHouseholdHead?->relationship_to_hh ?? $resident->relationship_to_hh_id),
            'sex' => (string) ($resident->sex?->sex ?? $resident->sex_id),
            'birth date' => $resident->date_of_birth?->format('Y-m-d') ?? '',
            'birth city' => (string) ($resident->birthPlace()['birth_city_municipality'] ?? ''),
            'birth barangay' => (string) ($resident->birthPlace()['birth_barangay'] ?? ''),
            'birth province' => (string) ($resident->birthPlace()['birth_province'] ?? ''),
            'birth country' => (string) ($resident->birthPlace()['birth_country'] ?? ''),
            'nationality' => (string) ($resident->nationality?->nationality ?? ''),
            'religion' => (string) ($resident->religion?->religion ?? ''),
            'ethnicity' => (string) ($resident->ethnicity?->ethnicity ?? ''),
            'marital status' => (string) ($resident->maritalStatus?->marital_status ?? $resident->marital_status_id),
            'clan' => (string) ($resident->clan?->clan_name ?? $resident->clan_id),
            'status' => (string) ($resident->status?->resident_status ?? $resident->resident_status_id),
            'household' => (string) $resident->household_id,
        ];
    }

    /**
     * @param  array<string, string>  $previous
     */
    private function logResidentFieldChanges(User $performedBy, Resident $updated, array $previous): void
    {
        $current = $this->residentAuditSnapshot($updated);

        foreach ($current as $target => $newValue) {
            $oldValue = $previous[$target] ?? '';

            if ($oldValue === $newValue) {
                continue;
            }

            $this->auditLogRepository->log(
                performedByUserId: $performedBy->user_id,
                actionId: Action::UPDATE,
                recordId: $updated->resident_id,
                description: 'Updated resident '.$target,
                oldValue: $oldValue,
                newValue: $newValue,
                target: $target,
                entity: 'resident',
            );
        }
    }

    /**
     * @return array{resident_id: int, last_name: string, first_name: string, full_name: string}
     */
    private function formatName(Resident $resident): array
    {
        return [
            'resident_id' => $resident->resident_id,
            'last_name' => $resident->last_name,
            'first_name' => $resident->first_name,
            'full_name' => $this->fullName($resident),
        ];
    }

    private function fullName(Resident $resident): string
    {
        $givenNames = collect([
            $resident->first_name,
            $resident->middle_name,
            $resident->suffix,
        ])->filter()->implode(' ');

        if ($givenNames === '') {
            return $resident->last_name;
        }

        return $resident->last_name.', '.$givenNames;
    }
}
