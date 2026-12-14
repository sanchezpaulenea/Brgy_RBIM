<?php

namespace App\Services\HouseholdManagement;

use App\Models\HouseholdManagement\Household;
use App\Models\HouseholdManagement\HouseholdStatus;
use App\Models\Logs\Action;
use App\Models\ResidentManagement\Demographic\RelationshipToHouseholdHead;
use App\Models\ResidentManagement\Demographic\Resident;
use App\Models\ResidentManagement\Demographic\ResidentStatus;
use App\Models\ResidentManagement\Demographic\Suffix;
use App\Models\UserManagement\User;
use App\Repositories\Interfaces\HouseholdManagement\HouseholdRepositoryInterface;
use App\Repositories\Interfaces\Logs\AuditLogRepositoryInterface;
use App\Repositories\Interfaces\ResidentManagement\Demographic\ResidentRepositoryInterface;
use App\Support\IdenticalWriteLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HouseholdServices
{
    public function __construct(
        protected HouseholdRepositoryInterface $householdRepository,
        protected ResidentRepositoryInterface $residentRepository,
        protected AuditLogRepositoryInterface $auditLogRepository,
        protected HouseholdQuestionsService $householdQuestionsService,
        protected PetCensusService $petCensusService,
    ) {}

    /**
     * Register a household and its head resident in one atomic transaction.
     *
     * household.head_resident_id and resident.household_id are circular NOT NULL
     * foreign keys. MySQL cannot defer those checks, so FK enforcement is turned
     * off only for the two inserts (and the head pointer update) inside this
     * transaction, then restored in finally so the connection never leaks the
     * disabled state.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createHousehold(User $performedBy, array $data): array
    {
        $headData = $data['head'];
        $confirmDuplicate = ! empty($data['confirm_duplicate']);

        return IdenticalWriteLock::acquire(IdenticalWriteLock::resident($headData), function () use ($performedBy, $data, $headData, $confirmDuplicate) {
            return DB::transaction(function () use ($performedBy, $data, $headData, $confirmDuplicate) {
                $this->assertHeadIsNotAlreadyRegistered($headData, $confirmDuplicate);

                $household = null;
                $resident = null;

                try {
                    $this->disableForeignKeyChecks();

                    $household = $this->householdRepository->create([
                        'clan_id' => $data['clan_id'] ?? null,
                        'street_id' => $data['street_id'],
                        'number_of_house_story' => $data['number_of_house_story'],
                        'number_of_basement_level' => $this->basementLevelFromData($data),
                        'house_number' => $data['house_number'] ?? null,
                        'registration_date' => now(),
                        'household_status_id' => $data['household_status_id'] ?? HouseholdStatus::ACTIVE,
                        'head_resident_id' => 0,
                    ]);

                    $resident = $this->residentRepository->create([
                        'last_name' => $headData['last_name'],
                        'first_name' => $headData['first_name'],
                        'middle_name' => $headData['middle_name'] ?? null,
                        'suffix_id' => Suffix::idMatchingLabel(
                            isset($headData['suffix']) ? (string) $headData['suffix'] : null,
                            'head.suffix',
                        ),
                        'relationship_to_hh_id' => RelationshipToHouseholdHead::HEAD,
                        'sex_id' => $headData['sex_id'],
                        'date_of_birth' => $headData['date_of_birth'],
                        'birth_barangay_id' => $headData['birth_barangay_id'] ?? null,
                        'birth_city_municipality_id' => $headData['birth_city_municipality_id'] ?? null,
                        'birth_province_id' => $headData['birth_province_id'] ?? null,
                        'birth_country_id' => $headData['birth_country_id'] ?? null,
                        'nationality_id' => $this->nullBlankLookupId($headData['nationality_id'] ?? null),
                        'religion_id' => $this->nullBlankLookupId($headData['religion_id'] ?? null),
                        'ethnicity_id' => $this->nullBlankLookupId($headData['ethnicity_id'] ?? null),
                        'marital_status_id' => $headData['marital_status_id'],
                        'clan_id' => $headData['clan_id'] ?? $data['clan_id'],
                        'resident_status_id' => $headData['resident_status_id'] ?? ResidentStatus::ACTIVE,
                        'household_id' => $household->household_id,
                        ...$this->headVerificationAttributes($performedBy, $headData),
                    ]);

                    $household = $this->householdRepository->updateHeadResident(
                        $household,
                        $resident->resident_id,
                    );
                } catch (UniqueConstraintViolationException $exception) {
                    $this->rethrowUnlessDuplicateLotBlock($exception);
                } finally {
                    $this->enableForeignKeyChecks();
                }

                if ($household === null || $resident === null) {
                    throw new \RuntimeException('Household registration did not produce both records.');
                }

                $this->auditLogRepository->log(
                    performedByUserId: $performedBy->user_id,
                    actionId: Action::CREATE,
                    recordId: $household->household_id,
                    description: 'Create household',
                    oldValue: null,
                    newValue: $this->householdAuditLabel($household),
                    target: 'household',
                    entity: 'household',
                );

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

                return $this->formatRecord($household);
            });
        });
    }

    /**
     * @param  array<string, mixed>  $headData
     */
    private function assertHeadIsNotAlreadyRegistered(array $headData, bool $confirmDuplicate): void
    {
        if ($confirmDuplicate) {
            return;
        }

        $samePerson = $this->residentRepository->findMatchingIdentity(
            (string) ($headData['last_name'] ?? ''),
            (string) ($headData['first_name'] ?? ''),
            isset($headData['middle_name']) ? (string) $headData['middle_name'] : null,
            isset($headData['suffix']) ? (string) $headData['suffix'] : null,
            (string) ($headData['date_of_birth'] ?? ''),
        );

        if ($samePerson !== null) {
            throw ValidationException::withMessages([
                'head.last_name' => ['This resident is already registered.'],
            ]);
        }
    }

    /**
     * @param  array{clan_id?: int, street_id?: int, household_status_id?: int}  $filters
     * @return array<int, array<string, mixed>>
     */
    public function listHouseholds(array $filters = []): array
    {
        return $this->householdRepository
            ->list($filters)
            ->map(fn (Household $household) => $this->formatListRecord($household))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function getHousehold(Household $household): array
    {
        $fresh = $this->householdRepository->findById($household->household_id, true);

        return $this->formatRecord($fresh ?? $household, includeResidents: true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateHousehold(User $performedBy, Household $household, array $data): array
    {
        unset($data['head_resident_id'], $data['head'], $data['has_basement']);

        if (array_key_exists('pets', $data)) {
            $pets = is_array($data['pets']) ? $data['pets'] : [];
            unset($data['pets']);
            $this->petCensusService->rejectPetsThatAreNotOnHousehold($household, $pets);
        }

        $this->assertNoActiveMembersWhenClosing($household, $data);

        $previous = $this->householdAuditSnapshot($household);

        return DB::transaction(function () use ($performedBy, $household, $data, $previous) {
            try {
                $updated = $this->householdRepository->update($household, $data);
            } catch (UniqueConstraintViolationException $exception) {
                $this->rethrowUnlessDuplicateLotBlock($exception);
            }

            $this->logHouseholdFieldChanges($performedBy, $updated, $previous);

            return $this->formatRecord($updated);
        });
    }

    /**
     * ID, optional clan verifier, and (for a head under 18) the reason and
     * supporting document. The encoder may confirm the head as verified
     * right away; the verifier is not required for a household head.
     *
     * @param  array<string, mixed>  $headData
     * @return array<string, mixed>
     */
    private function headVerificationAttributes(User $performedBy, array $headData): array
    {
        $attributes = [
            'id_type' => $headData['id_type'] ?? null,
            'id_number' => $headData['id_number'] ?? null,
            'verifier_resident_id' => isset($headData['verifier_resident_id']) ? (int) $headData['verifier_resident_id'] : null,
            'head_reason' => $headData['head_reason'] ?? null,
            'head_supporting_document_id' => isset($headData['head_supporting_document_id']) ? (int) $headData['head_supporting_document_id'] : null,
        ];

        if (! empty($headData['mark_verified']) && $performedBy->canVerifyResidents() && ! blank($attributes['id_type']) && ! blank($attributes['id_number'])) {
            $attributes['verification_status'] = Resident::VERIFIED;
            $attributes['verified_at'] = now();
            $attributes['verified_by_user_id'] = $performedBy->user_id;
        }

        return array_filter($attributes, fn ($value): bool => $value !== null);
    }

    /**
     * A household cannot be set Inactive or Archived while any of its
     * residents is still Active.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertNoActiveMembersWhenClosing(Household $household, array $data): void
    {
        $status = (int) ($data['household_status_id'] ?? 0);

        if (! in_array($status, [HouseholdStatus::INACTIVE, HouseholdStatus::ARCHIVE], true)
            || $status === (int) $household->household_status_id) {
            return;
        }

        $active = Resident::query()
            ->where('household_id', $household->household_id)
            ->where('resident_status_id', ResidentStatus::ACTIVE)
            ->count();

        if ($active > 0) {
            throw ValidationException::withMessages([
                'household_status_id' => [
                    sprintf(
                        'This household still has %d active %s. Change their status (or move them to another household) before setting the household to %s.',
                        $active,
                        $active === 1 ? 'member' : 'members',
                        $status === HouseholdStatus::ARCHIVE ? 'Archive' : 'Inactive',
                    ),
                ],
            ]);
        }
    }

    public function reassignHead(
        User $performedBy,
        Resident $formerHead,
        int $newHeadResidentId,
        int $formerHeadRelationshipId,
        ?int $supportingDocumentId = null,
    ): void {
        if ($formerHeadRelationshipId === RelationshipToHouseholdHead::HEAD) {
            throw ValidationException::withMessages([
                'former_head_relationship_to_hh_id' => [
                    'The former household head must be given a relationship other than Head.',
                ],
            ]);
        }

        $household = $this->householdRepository->lockById((int) $formerHead->household_id);

        if ($household === null) {
            throw ValidationException::withMessages([
                'new_head_resident_id' => ['The household for this resident does not exist.'],
            ]);
        }

        if ((int) $household->head_resident_id !== (int) $formerHead->resident_id) {
            return;
        }

        if ((int) $household->household_status_id !== HouseholdStatus::ACTIVE) {
            return;
        }

        if ($newHeadResidentId === (int) $formerHead->resident_id) {
            throw ValidationException::withMessages([
                'new_head_resident_id' => ['Select a different household member as the new household head.'],
            ]);
        }

        $newHead = $this->residentRepository->findById($newHeadResidentId);

        if ($newHead === null || (int) $newHead->household_id !== (int) $household->household_id) {
            throw ValidationException::withMessages([
                'new_head_resident_id' => ['The new household head must belong to this household.'],
            ]);
        }

        if ((int) $newHead->resident_status_id !== ResidentStatus::ACTIVE) {
            throw ValidationException::withMessages([
                'new_head_resident_id' => ['The new household head must have an active resident status.'],
            ]);
        }

        $age = $newHead->age();

        if ($age === null || $age < 15) {
            throw ValidationException::withMessages([
                'new_head_resident_id' => ['The new household head must be at least 15 years old.'],
            ]);
        }

        if (! $newHead->isVerified()) {
            throw ValidationException::withMessages([
                'new_head_resident_id' => ['The new household head must be a verified resident. Verify them first from their profile.'],
            ]);
        }

        $isNonRelative = in_array((int) $newHead->relationship_to_hh_id, RelationshipToHouseholdHead::NON_RELATIVES, true);

        if ($isNonRelative && $supportingDocumentId === null) {
            throw ValidationException::withMessages([
                'new_head_supporting_document_id' => ['Select the supporting document (for example, a last will and testament) for a non-relative new head.'],
            ]);
        }

        $previousHeadName = $this->fullName($formerHead);

        $this->residentRepository->update($newHead, array_filter([
            'relationship_to_hh_id' => RelationshipToHouseholdHead::HEAD,
            'head_supporting_document_id' => $isNonRelative ? $supportingDocumentId : null,
        ], fn ($value): bool => $value !== null));

        $updatedHousehold = $this->householdRepository->updateHeadResident($household, $newHeadResidentId);
        $freshNewHead = $this->residentRepository->findById($newHeadResidentId) ?? $newHead;

        $this->auditLogRepository->log(
            performedByUserId: $performedBy->user_id,
            actionId: Action::UPDATE,
            recordId: $updatedHousehold->household_id,
            description: 'Updated household head',
            oldValue: $previousHeadName,
            newValue: $this->fullName($freshNewHead),
            target: 'head',
            entity: 'household',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function formatListRecord(Household $household): array
    {
        $household->loadMissing(['clan', 'street', 'status', 'head']);

        return [
            'household_id' => $household->household_id,
            'clan_id' => $household->clan_id,
            'clan_name' => $household->clan?->clan_name,
            'street_id' => $household->street_id,
            'street_name' => $household->street?->street_name,
            'house_number' => $household->house_number,
            'number_of_house_story' => $household->number_of_house_story,
            'number_of_basement_level' => $household->number_of_basement_level,
            'registration_date' => $household->registration_date?->toDateTimeString(),
            'household_status_id' => $household->household_status_id,
            'household_status' => $household->status?->household_status,
            'head_resident_id' => $household->head_resident_id,
            'head_name' => $household->head !== null ? $this->fullName($household->head) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatRecord(Household $household, bool $includeResidents = false): array
    {
        $household->loadMissing([
            'clan',
            'street',
            'status',
            'head.sex',
            'head.nationality',
            'head.religion',
            'head.ethnicity',
            'head.maritalStatus',
            'head.migration.residentType',
            'head.status',
            'head.clan',
            'head.relationshipToHouseholdHead',
            'questions.ownershipOfHousingUnit',
            'questions.ownershipOfLot',
            'questions.fuelTypeForLighting',
            'questions.fuelTypeForCooking',
            'questions.mainSourceDrinkingWater',
            'questions.kitchenGarbageDisposal',
            'questions.toiletFacilityType',
            'questions.typeOfBuildingHouse',
            'questions.constructionMaterialOuterWall',
            'questions.commonDiseases',
            'questions.primaryNeeds',
            'questions.intendToStay.barangay.municipalityCity.province',
            'questions.femaleDeaths',
            'questions.childDeaths.sex',
            'pets.petStatus',
            'pets.breed.specie',
            'pets.breed',
            'pets.sex',
        ]);

        $payload = [
            'household_id' => $household->household_id,
            'clan_id' => $household->clan_id,
            'clan_name' => $household->clan?->clan_name,
            'street_id' => $household->street_id,
            'street_name' => $household->street?->street_name,
            'house_number' => $household->house_number,
            'number_of_house_story' => $household->number_of_house_story,
            'number_of_basement_level' => $household->number_of_basement_level,
            'registration_date' => $household->registration_date?->toDateTimeString(),
            'household_status_id' => $household->household_status_id,
            'household_status' => $household->status?->household_status,
            'head_resident_id' => $household->head_resident_id,
            'head' => $household->head !== null ? $this->formatResident($household->head) : null,
            'questions' => $household->questions !== null
                ? $this->householdQuestionsService->formatRecord($household->questions)
                : null,
            'pets' => $household->pets
                ->map(fn ($pet) => $this->petCensusService->formatRecord($pet))
                ->values()
                ->all(),
        ];

        if ($includeResidents) {
            $household->loadMissing([
                'residents.sex',
                'residents.nationality',
                'residents.religion',
                'residents.ethnicity',
                'residents.maritalStatus',
                'residents.migration.residentType',
                'residents.status',
                'residents.clan',
                'residents.relationshipToHouseholdHead',
            ]);

            $payload['residents'] = $household->residents
                ->map(fn (Resident $resident) => $this->formatResident($resident))
                ->values()
                ->all();
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatResident(Resident $resident): array
    {
        return [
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
            'is_verified' => $resident->isVerified(),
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
            'applicable_sections' => $resident->applicableSections(),
        ];
    }

    private function nullBlankLookupId(mixed $value): mixed
    {
        return $value === '' || $value === null ? null : $value;
    }

    private function householdAuditLabel(Household $household): string
    {
        if ($household->head !== null) {
            return $this->fullName($household->head);
        }

        return 'Household '.$household->household_id;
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

    /**
     * @return array{
     *     clan: string,
     *     street: string,
     *     house number: string,
     *     house stories: string,
     *     basement levels: string,
     *     status: string
     * }
     */
    private function householdAuditSnapshot(Household $household): array
    {
        $household->loadMissing(['clan', 'street', 'status']);

        return [
            'clan' => (string) ($household->clan?->clan_name ?? $household->clan_id),
            'street' => (string) ($household->street?->street_name ?? $household->street_id),
            'house number' => (string) ($household->house_number ?? ''),
            'house stories' => (string) ($household->number_of_house_story ?? ''),
            'basement levels' => (string) ($household->number_of_basement_level ?? ''),
            'status' => (string) ($household->status?->household_status ?? $household->household_status_id),
        ];
    }

    /**
     * @param  array{
     *     clan: string,
     *     street: string,
     *     house number: string,
     *     house stories: string,
     *     basement levels: string,
     *     status: string
     * }  $previous
     */
    private function logHouseholdFieldChanges(User $performedBy, Household $updated, array $previous): void
    {
        $current = $this->householdAuditSnapshot($updated);

        foreach ($current as $target => $newValue) {
            $oldValue = $previous[$target] ?? '';

            if ($oldValue === $newValue) {
                continue;
            }

            $this->auditLogRepository->log(
                performedByUserId: $performedBy->user_id,
                actionId: Action::UPDATE,
                recordId: $updated->household_id,
                description: 'Updated household '.$target,
                oldValue: $oldValue,
                newValue: $newValue,
                target: $target,
                entity: 'household',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function basementLevelFromData(array $data): int
    {
        if (array_key_exists('has_basement', $data) && ! $data['has_basement']) {
            return 0;
        }

        return (int) ($data['number_of_basement_level'] ?? 0);
    }

    private function rethrowUnlessDuplicateLotBlock(UniqueConstraintViolationException $exception): never
    {
        $message = strtolower($exception->getMessage());

        if (! str_contains($message, 'uq_lot_blk')
            && ! str_contains($message, 'uq_address')
            && ! str_contains($message, 'house_number')) {
            throw $exception;
        }

        throw ValidationException::withMessages([
            'house_number' => 'A household with this house number already exists.',
        ]);
    }

    private function disableForeignKeyChecks(): void
    {
        if (! $this->usesMysql()) {
            return;
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
    }

    private function enableForeignKeyChecks(): void
    {
        if (! $this->usesMysql()) {
            return;
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    private function usesMysql(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
}
