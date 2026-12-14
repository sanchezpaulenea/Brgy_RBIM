<?php

namespace App\Services;

use App\Models\BarangayPersonnel\BarangayPersonnel;
use App\Models\BarangayPersonnel\PersonnelPosition;
use App\Models\Certificate\Certificate;
use App\Models\Certificate\TypeOfCertificate;
use App\Models\Logs\Action;
use App\Models\ResidentManagement\Demographic\Ethnicity;
use App\Models\HouseholdManagement\Household;
use App\Models\ResidentManagement\Demographic\Resident;
use App\Models\ResidentManagement\Migration\Migration;
use App\Models\UserManagement\User;
use App\Repositories\Interfaces\BarangayPersonnel\BarangayPersonnelRepositoryInterface;
use App\Repositories\Interfaces\CertificateRepositoryInterface;
use App\Repositories\Interfaces\Logs\AuditLogRepositoryInterface;
use App\Repositories\Interfaces\ResidentManagement\Demographic\ResidentRepositoryInterface;
use App\Repositories\Interfaces\ResidentManagement\Economic\EconomicRepositoryInterface;
use App\Repositories\Interfaces\ResidentManagement\Migration\MigrationRepositoryInterface;
use App\Repositories\Interfaces\ResidentManagement\Sociocivic\SociocivicRepositoryInterface;
use App\Repositories\Interfaces\Setting\SettingRepositoryInterface;
use App\Repositories\Interfaces\TypeOfCertificateRepositoryInterface;
use App\Services\BarangayPersonnel\PunongBarangayName;
use App\Support\CertificateRules;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CertificateService
{
    public const MISSING_MIGRATION_WARNING = 'Resident type is not recorded (no Migration record).';

    public const NON_SOLO_PARENT_WARNING = 'Resident is recorded as Non-Solo Parent.';

    public const SIGNATURE_MISSING_WARNING = 'No Punong Barangay signature file is on record. The certificate was generated with a blank signature line.';

    public const MISSING_SOLO_PARENT_PRESIDENT = 'Register an active President of Solo Parent in Barangay Personnel.';

    public const MISSING_SOLO_PARENT_KAGAWAD = 'Register an active Kagawad on Social Services in Barangay Personnel.';

    private const SOLO_PARENT_PRESIDENT_POSITION = 'President of Solo Parent';

    private const SOLO_PARENT_KAGAWAD_POSITION = 'Kagawad on Social Services';

    /**
     * @var array{president_name: ?string, president_name_id: ?int, kagawad_name: ?string, social_service_kagawad_id: ?int}|null
     */
    private ?array $soloParentOfficialNamesCache = null;

    public function __construct(
        protected CertificateRepositoryInterface $certificateRepository,
        protected TypeOfCertificateRepositoryInterface $typeOfCertificateRepository,
        protected ResidentRepositoryInterface $residentRepository,
        protected MigrationRepositoryInterface $migrationRepository,
        protected SociocivicRepositoryInterface $sociocivicRepository,
        protected SettingRepositoryInterface $settingRepository,
        protected AuditLogRepositoryInterface $auditLogRepository,
        protected BarangayPersonnelRepositoryInterface $barangayPersonnelRepository,
        protected PunongBarangayName $punongBarangayName,
        protected EconomicRepositoryInterface $economicRepository,
        protected ResidentFlagService $flagService,
        protected LowIncomeService $lowIncomeService,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function listTypes(): array
    {
        return $this->typeOfCertificateRepository
            ->all()
            ->map(function (TypeOfCertificate $type): array {
                $config = $this->typeConfig((int) $type->type_of_certificate_id);

                return [
                    'type_of_certificate_id' => $type->type_of_certificate_id,
                    'type_of_certificate' => $type->type_of_certificate,
                    'title' => $config['title'] ?? $type->type_of_certificate,
                    'kind' => $config['kind'] ?? null,
                    'allows_signature' => (bool) ($config['allows_signature'] ?? false),
                    'print_purpose' => (bool) ($config['print_purpose'] ?? true),
                    'low_income_settings' => in_array($config['kind'] ?? null, ['low_income', 'low_income_amount'], true)
                        ? [
                            'annual_threshold' => $this->lowIncomeService->annualThreshold(),
                            'family_size' => $this->lowIncomeService->familySize(),
                        ]
                        : null,
                    'has_candidates' => $this->candidateFlag($config['kind'] ?? null) !== null,
                ];
            })
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function searchResidents(string $term, ?int $typeId = null): array
    {
        $type = $typeId === null ? null : $this->typeOfCertificateRepository->findById($typeId);

        $type = $type instanceof TypeOfCertificate ? $type : null;
        $candidates = array_flip($this->candidateIds($type));

        // Flagged candidates first; anyone can still be picked.
        return $this->residentRepository
            ->searchByName($term, 20)
            ->sortBy(fn (Resident $resident): int => isset($candidates[(int) $resident->resident_id]) ? 0 : 1)
            ->map(fn (Resident $resident): array => $this->residentRow($resident, $type, isset($candidates[(int) $resident->resident_id])))
            ->values()
            ->all();
    }

    /**
     * Flagged candidates for the Solo Parent and Low Income certificates,
     * shown before the requester search. Not every solo parent can be
     * identified this way, so the search stays open to everyone.
     *
     * @return array{label: ?string, residents: list<array<string, mixed>>}
     */
    public function candidates(?int $typeId): array
    {
        $type = $this->findType($typeId);
        $label = $this->candidateFlag($this->kind($type));

        if ($label === null) {
            return ['label' => null, 'residents' => []];
        }

        $ids = array_slice($this->candidateIds($type), 0, 30);

        $residents = Resident::query()
            ->with('status')
            ->whereIn('resident_id', $ids)
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get()
            ->map(fn (Resident $resident): array => $this->residentRow($resident, $type, true))
            ->values()
            ->all();

        return ['label' => self::candidateLabel($label), 'residents' => $residents];
    }

    private function candidateFlag(mixed $kind): ?string
    {
        return match ($kind) {
            'solo_parent' => ResidentFlagService::SOLO_PARENT_CANDIDATE,
            default => null,
        };
    }

    private static function candidateLabel(string $flag): string
    {
        return ResidentFlagService::TYPES[$flag]['label'];
    }

    /**
     * @return list<int>
     */
    private function candidateIds(?TypeOfCertificate $type): array
    {
        return match ($this->candidateFlag($this->kind($type))) {
            ResidentFlagService::SOLO_PARENT_CANDIDATE => $this->flagService->residentIds(ResidentFlagService::SOLO_PARENT_CANDIDATE),
            default => [],
        };
    }

    /**
     * One requester row with its eligibility for the given certificate type.
     *
     * @return array<string, mixed>
     */
    public function residentRow(Resident $resident, ?TypeOfCertificate $type = null, ?bool $isCandidate = null): array
    {
        $eligibility = $this->eligibility($resident, $type);
        $flag = $this->candidateFlag($this->kind($type));
        $isCandidate ??= $flag !== null && in_array((int) $resident->resident_id, $this->candidateIds($type), true);

        return [
            'resident_id' => $resident->resident_id,
            'candidate' => $flag !== null && $isCandidate ? self::candidateLabel($flag) : null,
            'name' => $this->residentListName($resident),
            'eligible' => $eligibility['eligible'],
            'reason' => $eligibility['reason'],
            'warnings' => $eligibility['warnings'],
            'missing_records' => $eligibility['missing_records'],
            'requires_representative' => $eligibility['requires_representative'],
            'requires_verifier' => $eligibility['requires_verifier'],
            'is_minor' => $eligibility['is_minor'],
            'resident_since_year' => $eligibility['resident_since_year'],
        ];
    }

    public function findType(?int $typeId): ?TypeOfCertificate
    {
        $type = $typeId === null ? null : $this->typeOfCertificateRepository->findById($typeId);

        return $type instanceof TypeOfCertificate ? $type : null;
    }

    /**
     * One row per resident, ordered by their most recent certificate.
     *
     * @return array<string, mixed>
     */
    public function historyResidents(?string $search, int $page = 1): array
    {
        $paginator = $this->certificateRepository->paginateResidentsWithCertificates($search, 20, $page);
        $residents = collect($paginator->items());
        $latest = $this->certificateRepository->latestForResidents(
            $residents->pluck('resident_id')->map(fn ($id): int => (int) $id)->all(),
        );

        return [
            'residents' => [
                'data' => $residents->map(function (Resident $resident) use ($latest): array {
                    $certificate = $latest->get($resident->resident_id);

                    return [
                        'resident_id' => $resident->resident_id,
                        'name' => $this->residentListName($resident),
                        'resident_status' => $resident->status?->resident_status,
                        'certificate_count' => (int) $resident->getAttribute('certificate_count'),
                        'latest_type_of_certificate' => $certificate?->type?->type_of_certificate,
                        'latest_purpose_of_request' => $certificate?->purpose_of_request,
                        'latest_date_of_issue' => $certificate?->date_of_issue
                            ?->timezone(config('app.timezone'))
                            ->format('Y-m-d H:i:s'),
                    ];
                })->all(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function history(Resident $resident, int $page = 1): array
    {
        $paginator = $this->certificateRepository->paginateForResident($resident->resident_id, 10, $page);

        $items = collect($paginator->items())->map(function (Certificate $certificate): array {
            return [
                'certificate_id' => $certificate->certificate_id,
                'type_of_certificate' => $certificate->type?->type_of_certificate,
                'purpose_of_request' => $certificate->purpose_of_request,
                'type_of_certificate_id' => $certificate->type_of_certificate_id,
                'representative_name' => $certificate->representative_name,
                'representative_relationship' => $certificate->representative_relationship,
                'representative_pronouns' => $certificate->representative_pronouns,
                'date_of_death' => $certificate->deathRecord?->date_of_death?->toDateString(),
                'include_income_amount' => (bool) $certificate->lowIncome?->include_income_amount,
                'stated_income_amount' => $certificate->lowIncome?->stated_income_amount,
                'place_of_death' => $certificate->deathRecord?->place_of_death,
                'cause_of_death' => $certificate->deathRecord?->cause_of_death,
                'ethnic_group' => $certificate->deathRecord?->ethnicity?->ethnicity,
                'resident_since_year' => $certificate->lowIncome?->resident_since?->year,
                'stated_civil_status' => $certificate->maritalStatusResident?->maritalStatus?->marital_status,
                'solo_parent_circumstance' => $certificate->soloParent?->circumstance,
                'solo_parent_president_name' => $certificate->soloParent?->president
                    ? $this->personnelPrintName($certificate->soloParent->president)
                    : null,
                'solo_parent_president_address' => $certificate->soloParent?->president_address,
                'solo_parent_neighbor_name' => $certificate->soloParent?->neighbor_name,
                'solo_parent_neighbor_address' => $certificate->soloParent?->neighbor_address,
                'solo_parent_supporting_document' => $certificate->soloParent?->supportingDocument?->supporting_document_name,
                'family_size' => $certificate->lowIncome?->family_size,
                'dependents' => $certificate->lowIncome?->dependents?->pluck('dependent_name')->all() ?? [],
                'solo_parent_kagawad_name' => $certificate->soloParent?->kagawad
                    ? $this->personnelPrintName($certificate->soloParent->kagawad)
                    : null,
                'children' => ($certificate->soloParent?->children ?? collect())->map(fn ($child): array => [
                    'child_name' => $child->child_name,
                    'date_of_birth' => $child->date_of_birth?->toDateString(),
                ])->all(),
                'date_of_issue' => $certificate->date_of_issue
                    ?->timezone(config('app.timezone'))
                    ->format('Y-m-d H:i:s'),
                'issuer_name' => $this->issuerHistoryName($certificate->issuer),
            ];
        })->all();

        $resident->loadMissing('status');

        return [
            'resident' => [
                'resident_id' => $resident->resident_id,
                'name' => $this->residentListName($resident),
                'resident_status' => $resident->status?->resident_status,
            ],
            'certificates' => [
                'data' => $items,
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'counts_by_type' => $this->certificateRepository
                ->countsByTypeForResident($resident->resident_id)
                ->map(fn (object $row): array => [
                    'type_of_certificate_id' => (int) $row->type_of_certificate_id,
                    'type_of_certificate' => $row->type_of_certificate,
                    'count' => (int) $row->certificate_count,
                ])
                ->all(),
        ];
    }

    /**
     * Rules come from CertificateRules. Hard blocks (status, Death/Deceased
     * mismatch, FTJS age/citizenship/job) make the resident unselectable.
     * Missing Migration/Economic records, a minor without representative,
     * and a transient without verifier only block issuance until resolved.
     *
     * @return array{
     *     eligible: bool,
     *     reason: ?string,
     *     warnings: list<string>,
     *     missing_records: list<string>,
     *     requires_representative: bool,
     *     requires_verifier: bool,
     *     is_minor: bool,
     *     is_transient: bool
     * }
     */
    public function eligibility(Resident $resident, ?TypeOfCertificate $type = null): array
    {
        $resident->loadMissing(['status', 'nationality']);
        $kind = $this->kind($type);
        $residentId = (int) $resident->resident_id;
        $migration = $this->migrationRepository->latestForResident($residentId);
        $economic = $this->economicRepository->findByResidentId($residentId);

        $rules = CertificateRules::evaluate([
            'kind' => $kind,
            'status' => (string) ($resident->status?->resident_status ?? ''),
            'age' => $resident->age(),
            'nationality' => $resident->nationality?->nationality,
            'has_migration' => $migration instanceof Migration,
            'is_transient' => $migration instanceof Migration && $this->isTransient($migration),
            'has_economic' => $economic !== null,
            'is_verified' => $resident->isVerified(),
            'source_of_income' => $economic?->sourceOfIncome?->source_of_income,
            'work_status' => $economic?->statusOfWorkBusiness?->status_of_work_business,
            'monthly_income' => $economic?->monthly_income,
        ]);

        $warnings = [];

        if ($rules['eligible']) {
            if (! $migration instanceof Migration && ! in_array('migration', $rules['missing_records'], true) && $kind !== 'death') {
                $warnings[] = self::MISSING_MIGRATION_WARNING;
            }

            if ($kind === 'solo_parent') {
                $sociocivic = $this->sociocivicRepository->findByResidentId($residentId);
                $soloParent = mb_strtolower(trim((string) ($sociocivic?->soloParentStatus?->solo_parent_status ?? '')));

                if ($sociocivic !== null && $soloParent === 'non-solo parent') {
                    $warnings[] = self::NON_SOLO_PARENT_WARNING;
                }
            }
        }

        $isLowIncome = in_array($kind, ['low_income', 'low_income_amount'], true);

        return [
            'eligible' => $rules['eligible'],
            'reason' => $rules['reason'],
            'warnings' => $warnings,
            'missing_records' => $rules['missing_records'],
            'requires_representative' => $rules['requires_representative'],
            'requires_verifier' => $rules['requires_verifier'],
            'is_minor' => $rules['is_minor'],
            'is_transient' => $rules['is_transient'],
            'resident_since_year' => $isLowIncome ? $this->residentSinceYear($migration) : null,
        ];
    }

    /**
     * The year the resident began living in the barangay, from the
     * Migration record's date of transfer (the birth date for residents
     * living here since birth).
     */
    private function residentSinceYear(?Migration $migration): ?int
    {
        $date = $migration?->date_of_transfer_in_brgy;

        return $date === null ? null : (int) $date->year;
    }

    /**
     * Registered residents who may act as representative or transient
     * verifier for the owner: active members of the owner's household,
     * then active residents of other households in the same clan.
     *
     * @return array{household: list<array<string, mixed>>, clan: list<array<string, mixed>>, clan_name: ?string}
     */
    public function relatedResidents(Resident $owner, ?string $search = null): array
    {
        $owner->loadMissing(['household.clan', 'clan']);

        return $this->relatedToHousehold(
            (int) $owner->household_id,
            $this->clanIdOf($owner),
            $owner->household?->clan?->clan_name ?? $owner->clan?->clan_name,
            (int) $owner->resident_id,
            $search,
        );
    }

    /**
     * Same lists for someone not registered yet: active members of the
     * claimed household, then active residents of other households in its
     * clan.
     *
     * @return array{household: list<array<string, mixed>>, clan: list<array<string, mixed>>, clan_name: ?string}
     */
    public function relatedResidentsOfHousehold(Household $household, ?int $excludeResidentId = null, ?string $search = null): array
    {
        $household->loadMissing('clan');

        return $this->relatedToHousehold(
            (int) $household->household_id,
            $household->clan_id === null ? null : (int) $household->clan_id,
            $household->clan?->clan_name,
            $excludeResidentId,
            $search,
        );
    }

    /**
     * Active residents of a clan, for a head whose household is not saved yet.
     *
     * @return array{household: list<array<string, mixed>>, clan: list<array<string, mixed>>, clan_name: ?string}
     */
    public function relatedResidentsOfClan(int $clanId, ?int $excludeResidentId = null, ?string $search = null): array
    {
        $clanName = DB::table('clan')->where('clan_id', $clanId)->value('clan_name');

        return $this->relatedToHousehold(0, $clanId, $clanName, $excludeResidentId, $search);
    }

    /**
     * The picked resident, only if they are an active member of the clan.
     */
    public function findRelatedToClan(int $clanId, int $residentId, ?int $excludeResidentId = null): ?Resident
    {
        return $this->relatedQuery($excludeResidentId)
            ->where('resident_id', $residentId)
            ->where(function ($query) use ($clanId) {
                $query->whereHas('household', fn ($related) => $related->where('clan_id', $clanId))
                    ->orWhere('clan_id', $clanId);
            })
            ->first();
    }

    /**
     * The picked resident, only if they are an active member of the household
     * or of another household in its clan.
     */
    public function findRelatedToHousehold(Household $household, int $residentId, ?int $excludeResidentId = null): ?Resident
    {
        $clanId = $household->clan_id === null ? null : (int) $household->clan_id;

        return $this->relatedQuery($excludeResidentId)
            ->where('resident_id', $residentId)
            ->where(function ($query) use ($household, $clanId) {
                $query->where('household_id', $household->household_id);

                if ($clanId !== null) {
                    $query->orWhereHas('household', fn ($related) => $related->where('clan_id', $clanId))
                        ->orWhere('clan_id', $clanId);
                }
            })
            ->first();
    }

    /**
     * @return array{household: list<array<string, mixed>>, clan: list<array<string, mixed>>, clan_name: ?string}
     */
    private function relatedToHousehold(int $householdId, ?int $clanId, mixed $clanName, ?int $excludeResidentId, ?string $search): array
    {
        $like = $search !== null && trim($search) !== ''
            ? '%'.mb_strtolower(trim($search)).'%'
            : null;

        $household = $this->relatedQuery($excludeResidentId)
            ->where('household_id', $householdId)
            ->get();

        $clan = collect();

        if ($clanId !== null) {
            $clan = $this->relatedQuery($excludeResidentId)
                ->where('household_id', '!=', $householdId)
                ->where(function ($query) use ($clanId) {
                    $query->whereHas('household', fn ($related) => $related->where('clan_id', $clanId))
                        ->orWhere('clan_id', $clanId);
                })
                ->when($like !== null, function ($query) use ($like) {
                    $query->where(function ($inner) use ($like) {
                        $inner->whereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw("LOWER(COALESCE(middle_name, '')) LIKE ?", [$like])
                            ->orWhereRaw('LOWER(last_name) LIKE ?', [$like]);
                    });
                })
                ->limit(30)
                ->get();
        }

        return [
            'household' => $household->map(fn (Resident $resident) => $this->relatedRow($resident, 'household'))->values()->all(),
            'clan' => $clan->map(fn (Resident $resident) => $this->relatedRow($resident, 'clan'))->values()->all(),
            'clan_name' => $clanName !== null ? (string) $clanName : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preview(array $input, ?User $issuer = null): array
    {
        $type = $this->requireType((int) $input['type_of_certificate_id']);
        $resident = $this->requireResident((int) $input['resident_id']);
        $eligibility = $this->eligibility($resident, $type);
        $warnings = $eligibility['warnings'];

        if ($this->kind($type) === 'solo_parent') {
            $officials = $this->soloParentOfficialNames();

            if ($officials['president_name'] === null) {
                $warnings[] = self::MISSING_SOLO_PARENT_PRESIDENT;
            }

            if ($officials['kagawad_name'] === null) {
                $warnings[] = self::MISSING_SOLO_PARENT_KAGAWAD;
            }
        }

        $issuedAt = now();
        $issuer?->loadMissing('personnel.position');
        $details = $this->certificateDetails($input, $type, owner: $resident);
        $embedSignature = false;
        $document = $this->buildDocument(
            $type,
            $resident,
            $details['purpose_of_request'],
            $issuedAt,
            $this->overrides($input),
            $embedSignature,
            $issuer,
            $details,
        );

        return [
            'eligible' => $eligibility['eligible'],
            'reason' => $eligibility['reason'],
            'warnings' => $warnings,
            'missing_records' => $eligibility['missing_records'],
            'requires_representative' => $eligibility['requires_representative'],
            'requires_verifier' => $eligibility['requires_verifier'],
            'is_minor' => $eligibility['is_minor'],
            'resident_since_year' => $eligibility['resident_since_year'],
            'income_assessment' => $details['low_income_assessment'] ?? null,
            'issue_block' => $this->issuerBlock($issuer),
            'document' => $document,
        ];
    }

    /**
     * Inserts the certificate, writes both audit rows, and renders the PDF
     * in one transaction. A render failure rolls the insert back.
     *
     * @param  array<string, mixed>  $input
     * @return array{pdf: string, certificate_id: int, filename: string, warnings: list<string>}
     */
    public function issue(array $input, User $issuer): array
    {
        $type = $this->requireType((int) $input['type_of_certificate_id']);
        $resident = $this->requireResident((int) $input['resident_id']);
        $eligibility = $this->eligibility($resident, $type);

        if (! $eligibility['eligible']) {
            throw ValidationException::withMessages([
                'resident_id' => $eligibility['reason'] ?? 'This resident is not eligible for a certificate.',
            ]);
        }

        $this->assertIssuable($eligibility, $input);

        $issuer->loadMissing('personnel.position');

        if ($issuer->personnel_id === null || $issuer->personnel === null) {
            throw ValidationException::withMessages([
                'issuer' => 'Your account has no linked personnel record, so it cannot issue a certificate.',
            ]);
        }

        $attachSignature = (bool) ($input['attach_pb_signature'] ?? false);
        $this->assertSignatureAllowed($type, $attachSignature);
        $signature = $this->signatureChoice($attachSignature);

        $details = $this->certificateDetails($input, $type, requireOfficials: true, owner: $resident, strict: true, verifier: $eligibility['requires_verifier']);
        $overrides = $this->overrides($input);
        $issuedAt = now();
        $captain = $this->activePunongBarangay();

        return DB::transaction(function () use ($type, $resident, $details, $issuedAt, $overrides, $signature, $issuer, $captain): array {
            $certificate = $this->certificateRepository->create([
                'resident_id' => $resident->resident_id,
                'date_of_issue' => $issuedAt->toDateTimeString(),
                'type_of_certificate_id' => $type->type_of_certificate_id,
                'issuer_id' => $issuer->user_id,
                'resident_marital_status_id' => $resident->resident_id,
                'resident_gender_id' => $resident->resident_id,
                'brgy_captain_id' => $captain->personnel_id,
                ...$this->storedAttributes($details, $resident),
            ]);

            $document = $this->buildDocument(
                $type,
                $resident,
                $details['purpose_of_request'],
                $issuedAt,
                $overrides,
                $signature['embed'],
                $issuer,
                $details,
                (int) $certificate->certificate_id,
            );

            $this->auditLogRepository->log(
                performedByUserId: $issuer->user_id,
                actionId: Action::CREATE,
                recordId: (int) $certificate->certificate_id,
                description: 'Create certificate',
                oldValue: null,
                newValue: $this->clipAudit((string) $type->type_of_certificate, false),
                target: 'record',
                entity: 'certificate',
            );

            $this->logPrint($issuer, (int) $certificate->certificate_id, $signature['audit']);

            $pdf = $this->renderPdf($document);

            return [
                'pdf' => $pdf,
                'certificate_id' => (int) $certificate->certificate_id,
                'filename' => (Str::slug((string) $type->type_of_certificate) ?: 'certificate').'.pdf',
                'warnings' => $signature['warnings'],
            ];
        });
    }

    /**
     * Updates an issued certificate and prints it again. Issuer, resident,
     * certificate type, and the original issue date stay as stored.
     *
     * @param  array<string, mixed>  $input
     * @return array{pdf: string, certificate_id: int, filename: string, warnings: list<string>}
     */
    public function revise(array $input, Certificate $certificate, User $editor): array
    {
        $type = $this->requireType((int) $certificate->type_of_certificate_id);
        $resident = $this->requireResident((int) $certificate->resident_id);

        if ((int) $input['type_of_certificate_id'] !== (int) $type->type_of_certificate_id) {
            throw ValidationException::withMessages([
                'type_of_certificate_id' => 'The certificate type cannot be changed after it is issued.',
            ]);
        }

        if ((int) $input['resident_id'] !== (int) $resident->resident_id) {
            throw ValidationException::withMessages([
                'resident_id' => 'The certificate owner cannot be changed after it is issued.',
            ]);
        }

        // Revisions keep the original issuance rules: only the status and
        // Death/Deceased checks apply, so older certificates can be reprinted.
        $eligibility = $this->eligibility($resident, $this->kind($type) === 'death' ? $type : null);

        if (! $eligibility['eligible']) {
            throw ValidationException::withMessages([
                'resident_id' => $eligibility['reason'] ?? 'This resident is not eligible for a certificate.',
            ]);
        }

        $editor->loadMissing('personnel.position');
        $attachSignature = (bool) ($input['attach_pb_signature'] ?? false);
        $this->assertSignatureAllowed($type, $attachSignature);
        $signature = $this->signatureChoice($attachSignature);
        $details = $this->certificateDetails($input, $type, requireOfficials: true, owner: $resident, strict: true, verifier: $certificate->verifier_resident_id !== null);
        $overrides = $this->overrides($input);
        $issuedAt = $certificate->date_of_issue ?? now();

        $certificate->loadMissing(['soloParent', 'soloParentChildren']);

        return DB::transaction(function () use ($certificate, $type, $resident, $details, $issuedAt, $overrides, $signature, $editor): array {
            $this->auditFieldChanges($certificate, $details, $editor);

            $certificate = $this->certificateRepository->update($certificate, $this->storedAttributes($details, $resident));

            $document = $this->buildDocument(
                $type,
                $resident,
                $details['purpose_of_request'],
                $issuedAt,
                $overrides,
                $signature['embed'],
                $editor,
                $details,
                (int) $certificate->certificate_id,
            );

            $this->logPrint($editor, (int) $certificate->certificate_id, $signature['audit']);
            $pdf = $this->renderPdf($document);

            return [
                'pdf' => $pdf,
                'certificate_id' => (int) $certificate->certificate_id,
                'filename' => (Str::slug((string) $type->type_of_certificate) ?: 'certificate').'.pdf',
                'warnings' => $signature['warnings'],
            ];
        });
    }

    public function signatureResponse(): StreamedResponse
    {
        $path = $this->availableSignaturePath();

        if ($path === null) {
            abort(404, 'No Punong Barangay signature uploaded.');
        }

        return Storage::disk((string) config('certificates.signature_disk'))->response(
            $path,
            'punong_barangay.png',
            ['Content-Type' => 'image/png'],
        );
    }

    public function signatureIsAvailable(): bool
    {
        return $this->availableSignaturePath() !== null;
    }

    /**
     * @param  array<string, mixed>  $document
     */
    public function renderPdf(array $document): string
    {
        $fonts = $this->arialFontSources();
        $fontDirectory = $fonts['regular'] !== '' ? dirname($fonts['regular']) : null;

        if ($fontDirectory !== null && ! is_dir(storage_path('fonts'))) {
            mkdir(storage_path('fonts'), 0755, true);
        }

        $pdf = Pdf::loadView('certificates.show', [
            'document' => $document,
            'arialFonts' => $fonts,
        ]);

        $options = $pdf->getDomPDF()->getOptions();
        $options->setIsFontSubsettingEnabled(true);

        if ($fontDirectory !== null) {
            $chroot = $options->getChroot();
            $chroot[] = $fontDirectory;
            $options->setChroot($chroot);
            $options->setDefaultFont('Arial');
        }

        $paper = (string) ($document['paper'] ?? config('certificates.paper', 'legal'));

        return $pdf
            ->setPaper($paper, (string) config('certificates.orientation', 'portrait'))
            ->output();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function typeConfig(int $typeId): ?array
    {
        $config = config('certificate_types.'.$typeId);

        return is_array($config) ? $config : null;
    }

    private function requireType(int $typeId): TypeOfCertificate
    {
        $type = $this->typeOfCertificateRepository->findById($typeId);

        if (! $type instanceof TypeOfCertificate || $this->typeConfig($typeId) === null) {
            throw ValidationException::withMessages([
                'type_of_certificate_id' => 'Select a certificate type.',
            ]);
        }

        return $type;
    }

    private function requireResident(int $residentId): Resident
    {
        $resident = $this->residentRepository->findForCertificate($residentId);

        if (! $resident instanceof Resident) {
            throw ValidationException::withMessages([
                'resident_id' => 'Select a resident.',
            ]);
        }

        return $resident;
    }

    /**
     * Blocks issuance until missing records, a minor's representative, and a
     * transient's verifier are in place. Field formats are checked by the
     * form request; this covers what depends on the resident's records.
     *
     * @param  array{missing_records: list<string>, requires_representative: bool, requires_verifier: bool, is_minor?: bool}  $eligibility
     * @param  array<string, mixed>  $input
     */
    private function assertIssuable(array $eligibility, array $input): void
    {
        $labels = ['demographics' => 'date of birth and nationality (Demographics)', 'migration' => 'Migration', 'economic' => 'Economic'];
        $missing = array_map(fn (string $section) => $labels[$section] ?? $section, $eligibility['missing_records']);

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'resident_id' => 'Add the resident\'s '.implode(' and ', $missing).' record before issuing this certificate.',
            ]);
        }

        if ($eligibility['requires_representative'] && ! (bool) ($input['representative_requested'] ?? false)) {
            throw ValidationException::withMessages([
                'representative_requested' => ($eligibility['is_minor'] ?? false)
                    ? 'A resident under 18 needs a representative for this certificate.'
                    : 'This certificate must be requested by a representative.',
            ]);
        }

        if (! $eligibility['requires_verifier']) {
            return;
        }

        $errors = [];

        if (empty($input['verifier_resident_id'])) {
            $errors['verifier_resident_id'] = 'Pick a verifier from the transient resident\'s household or clan members.';
        }

        if ($this->blankToNull($input['verifier_id_type'] ?? null) === null) {
            $errors['verifier_id_type'] = 'Enter the verifier\'s ID type.';
        }

        if ($this->blankToNull($input['verifier_id_number'] ?? null) === null) {
            $errors['verifier_id_number'] = 'Enter the verifier\'s ID number.';
        }

        if (! (bool) ($input['verifier_letter_presented'] ?? false)) {
            $errors['verifier_letter_presented'] = 'Confirm that the verifier\'s signed letter was presented.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The picked resident, only if it is in the owner's household or clan.
     */
    private function mappedResident(?Resident $owner, mixed $residentId): ?Resident
    {
        if (! $owner instanceof Resident || ! is_numeric($residentId) || (int) $residentId <= 0) {
            return null;
        }

        $id = (int) $residentId;
        $owner->loadMissing(['household', 'clan']);
        $clanId = $this->clanIdOf($owner);

        return $this->relatedQuery((int) $owner->resident_id)
            ->where('resident_id', $id)
            ->where(function ($query) use ($owner, $clanId) {
                $query->where('household_id', $owner->household_id);

                if ($clanId !== null) {
                    $query->orWhereHas('household', fn ($household) => $household->where('clan_id', $clanId))
                        ->orWhere('clan_id', $clanId);
                }
            })
            ->first();
    }

    private function clanIdOf(Resident $owner): ?int
    {
        $clanId = $owner->household?->clan_id ?? $owner->clan_id;

        return $clanId === null ? null : (int) $clanId;
    }

    /**
     * @return Builder<Resident>
     */
    private function relatedQuery(?int $excludeResidentId): Builder
    {
        return Resident::query()
            ->with(['sex', 'relationshipToHouseholdHead', 'nameSuffix'])
            ->when($excludeResidentId !== null, fn ($query) => $query->where('resident_id', '!=', $excludeResidentId))
            ->whereHas('status', fn ($status) => $status->whereRaw('LOWER(resident_status) = ?', ['active']))
            ->orderBy('last_name')
            ->orderBy('first_name');
    }

    /**
     * @return array<string, mixed>
     */
    private function relatedRow(Resident $resident, string $scope): array
    {
        return [
            'resident_id' => (int) $resident->resident_id,
            'name' => $this->titleCase($this->personName($resident)),
            'list_name' => $this->residentListName($resident),
            'age' => $resident->age(),
            'is_verified' => $resident->isVerified(),
            'relationship_to_hh' => $resident->relationshipToHouseholdHead?->relationship_to_hh,
            'pronouns' => $this->pronounsFor($resident),
            'scope' => $scope,
        ];
    }

    private function pronounsFor(Resident $resident): string
    {
        return match (mb_strtolower(trim((string) ($resident->sex?->sex ?? '')))) {
            'male' => 'he/him/his',
            'female' => 'she/her/hers',
            default => 'they/them/their',
        };
    }

    private function isTransient(Migration $migration): bool
    {
        $typeName = mb_strtolower(trim((string) ($migration->residentType?->resident_type ?? '')));

        return $typeName === 'transient';
    }

    private function kind(?TypeOfCertificate $type): ?string
    {
        if (! $type instanceof TypeOfCertificate) {
            return null;
        }

        $kind = $this->typeConfig((int) $type->type_of_certificate_id)['kind'] ?? null;

        return is_string($kind) && $kind !== '' ? $kind : null;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{resident_name: ?string, address: ?string, requested_by: ?string}
     */
    private function overrides(array $input): array
    {
        $overrides = is_array($input['overrides'] ?? null) ? $input['overrides'] : [];

        return [
            'resident_name' => $this->blankToNull($overrides['resident_name'] ?? null),
            'address' => $this->blankToNull($overrides['address'] ?? null),
            'requested_by' => $this->blankToNull($overrides['requested_by'] ?? null),
        ];
    }

    private function blankToNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function titleCase(string $value): string
    {
        return Str::of($value)->squish()->title()->toString();
    }

    private function relationshipCase(string $value): string
    {
        return Str::ucfirst(Str::lower(Str::squish($value)));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *     purpose_of_request: string,
     *     representative_name: ?string,
     *     representative_relationship: ?string,
     *     date_of_death: ?string,
     *     include_income_amount: int,
     *     stated_income_amount: ?string,
     *     place_of_death: ?string,
     *     cause_of_death: ?string,
     *     ethnic_group: ?string,
     *     resident_since_year: ?int,
     *     stated_civil_status: ?string,
     *     solo_parent: ?array<string, mixed>
     * }
     */
    private function certificateDetails(
        array $input,
        TypeOfCertificate $type,
        bool $requireOfficials = false,
        ?Resident $owner = null,
        bool $strict = false,
        bool $verifier = false,
    ): array {
        $kind = $this->kind($type);
        $requested = (bool) ($input['representative_requested'] ?? false);
        $representativeName = null;
        $representativeId = null;
        $relationship = null;
        $pronouns = null;

        if ($requested) {
            $representativeName = $this->titleCase((string) ($input['representative_name'] ?? ''));
            $relationship = $this->relationshipCase((string) ($input['representative_relationship'] ?? ''));
            $representativeName = $representativeName !== '' ? $representativeName : null;
            $relationship = $relationship !== '' ? $relationship : null;
            $pronouns = $this->blankToNull(isset($input['representative_pronouns']) ? (string) $input['representative_pronouns'] : null);
            $pronouns = $pronouns === null ? null : mb_strtolower($pronouns, 'UTF-8');

            $mapped = $this->mappedResident($owner, $input['representative_resident_id'] ?? null);

            if ($strict && $mapped instanceof Resident && ($mapped->age() ?? 0) < CertificateRules::ADULT_AGE) {
                throw ValidationException::withMessages([
                    'representative_resident_id' => 'The representative must be 18 years old or above.',
                ]);
            }

            if ($strict && $mapped instanceof Resident && ! $mapped->isVerified()) {
                throw ValidationException::withMessages([
                    'representative_resident_id' => 'The representative must be a verified resident.',
                ]);
            }

            if ($mapped instanceof Resident) {
                $representativeId = (int) $mapped->resident_id;
                $representativeName = $this->titleCase($this->personName($mapped));
                $pronouns ??= $this->pronounsFor($mapped);
            } elseif ($strict && ! empty($input['representative_resident_id'])) {
                throw ValidationException::withMessages([
                    'representative_resident_id' => 'Pick the representative from the requester\'s household or clan members.',
                ]);
            }
        }

        $verifierDetails = [
            'verifier_resident_id' => null,
            'verifier_id_type' => null,
            'verifier_id_number' => null,
            'verifier_letter_presented' => 0,
        ];

        if ($verifier) {
            $verifierResident = $this->mappedResident($owner, $input['verifier_resident_id'] ?? null);

            if ($strict && ! $verifierResident instanceof Resident) {
                throw ValidationException::withMessages([
                    'verifier_resident_id' => 'Pick the verifier from the requester\'s household or clan members.',
                ]);
            }

            if ($strict && $verifierResident instanceof Resident && ($verifierResident->age() ?? 0) < CertificateRules::ADULT_AGE) {
                throw ValidationException::withMessages([
                    'verifier_resident_id' => 'The verifier must be 18 years old or above.',
                ]);
            }

            if ($strict && $verifierResident instanceof Resident && ! $verifierResident->isVerified()) {
                throw ValidationException::withMessages([
                    'verifier_resident_id' => 'The verifier must be a verified resident.',
                ]);
            }

            $verifierDetails = [
                'verifier_resident_id' => $verifierResident instanceof Resident ? (int) $verifierResident->resident_id : null,
                'verifier_id_type' => $this->blankToNull($input['verifier_id_type'] ?? null),
                'verifier_id_number' => $this->blankToNull($input['verifier_id_number'] ?? null),
                'verifier_letter_presented' => (bool) ($input['verifier_letter_presented'] ?? false) ? 1 : 0,
            ];
        }

        $dateOfDeath = null;
        $placeOfDeath = null;
        $causeOfDeath = null;
        $ethnicGroup = null;

        if ($kind === 'death') {
            if (! empty($input['date_of_death'])) {
                $dateOfDeath = Carbon::parse((string) $input['date_of_death'])->toDateString();
            }

            $placeOfDeath = $this->lowerText($input['place_of_death'] ?? null);
            $causeOfDeath = $this->lowerText($input['cause_of_death'] ?? null);
            $ethnicGroup = $this->blankToNull($input['ethnic_group'] ?? null);
            $ethnicGroup = $ethnicGroup === null ? null : $this->titleCase($ethnicGroup);
        }

        $includeIncome = $kind === 'low_income_amount';
        $isLowIncome = in_array($kind, ['low_income', 'low_income_amount'], true);
        $amount = null;
        $dependents = [];
        $assessment = null;

        if ($isLowIncome && $owner instanceof Resident) {
            $dependents = $this->lowIncomeDependents($input, $owner, $strict);
            $assessment = $this->lowIncomeService->assessFor(
                $this->monthlyIncomeOf($owner),
                count($dependents),
            );
        }

        // The printed threshold is the Settings threshold scaled to the
        // applicant's family size (the applicant plus dependents).
        if ($includeIncome && $assessment !== null) {
            $amount = number_format($assessment['family_threshold'], 2, '.', '');
        }

        $needsSince = $kind === 'low_income' && ! $includeIncome;
        $needsCivil = $kind === 'good_moral' || $needsSince;
        $sinceYear = null;

        if ($needsSince && isset($input['resident_since_year']) && $input['resident_since_year'] !== null && $input['resident_since_year'] !== '') {
            $sinceYear = (int) $input['resident_since_year'];
        }

        // The Migration record is the source of truth for residency.
        if ($needsSince && $owner instanceof Resident) {
            $sinceYear = $this->residentSinceYear($this->migrationRepository->latestForResident((int) $owner->resident_id)) ?? $sinceYear;
        }

        $civilStatus = null;

        if ($needsCivil) {
            $civilStatus = $this->blankToNull($input['stated_civil_status'] ?? null);
            $civilStatus = $civilStatus === null ? null : Str::ucfirst(Str::lower(Str::squish($civilStatus)));
        }

        return [
            'purpose_of_request' => $this->titleCase((string) $input['purpose_of_request']),
            'representative_name' => $representativeName,
            'representative_resident_id' => $representativeId,
            'representative_relationship' => $relationship,
            'representative_pronouns' => $pronouns,
            ...$verifierDetails,
            'date_of_death' => $dateOfDeath,
            'include_income_amount' => $includeIncome ? 1 : 0,
            'stated_income_amount' => $includeIncome ? $amount : null,
            'place_of_death' => $placeOfDeath,
            'cause_of_death' => $causeOfDeath,
            'ethnic_group' => $ethnicGroup,
            'resident_since_year' => $sinceYear,
            'stated_civil_status' => $civilStatus,
            'solo_parent' => $kind === 'solo_parent' ? $this->soloParentDetails($input, $requireOfficials) : null,
            'low_income_dependents' => $dependents,
            'low_income_assessment' => $assessment,
        ];
    }

    /**
     * The applicant's monthly income from their Economic record.
     */
    private function monthlyIncomeOf(Resident $resident): ?float
    {
        $income = $this->economicRepository->findByResidentId((int) $resident->resident_id)?->monthly_income;

        return is_numeric($income) ? (float) $income : null;
    }

    /**
     * Dependents named on a Low Income certificate: active members of the
     * applicant's household picked from the list, or people typed in who
     * are not household members or residents.
     *
     * @param  array<string, mixed>  $input
     * @return list<array{resident_id: ?int, dependent_name: string}>
     */
    private function lowIncomeDependents(array $input, Resident $owner, bool $strict): array
    {
        $rows = is_array($input['dependents'] ?? null) ? $input['dependents'] : [];
        $members = collect($this->householdMembers($owner))->keyBy('resident_id');
        $dependents = [];
        $seen = [];

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $residentId = is_numeric($row['resident_id'] ?? null) && (int) $row['resident_id'] > 0 ? (int) $row['resident_id'] : null;
            $name = $this->blankToNull(isset($row['dependent_name']) ? (string) $row['dependent_name'] : null);

            if ($residentId !== null) {
                $member = $members->get($residentId);

                if ($member === null) {
                    if ($strict) {
                        throw ValidationException::withMessages([
                            "dependents.{$index}.resident_id" => 'Pick the dependent from the applicant\'s household members, or type the name of someone outside the household.',
                        ]);
                    }

                    continue;
                }

                $name = $member['name'];
            }

            if ($name === null) {
                continue;
            }

            $key = $residentId !== null ? 'id:'.$residentId : 'name:'.mb_strtolower($name);

            if (isset($seen[$key])) {
                if ($strict) {
                    throw ValidationException::withMessages([
                        "dependents.{$index}.dependent_name" => 'Each dependent can only be listed once.',
                    ]);
                }

                continue;
            }

            $seen[$key] = true;
            $dependents[] = [
                'resident_id' => $residentId,
                'dependent_name' => $this->titleCase($name),
            ];
        }

        return $dependents;
    }

    /**
     * Active members of the resident's household, except the resident, for
     * the Low Income dependents list.
     *
     * @return list<array{resident_id: int, name: string, label: string}>
     */
    private function householdMembers(Resident $resident): array
    {
        $householdId = (int) ($resident->household_id ?? 0);

        if ($householdId === 0) {
            return [];
        }

        return $this->relatedQuery((int) $resident->resident_id)
            ->where('household_id', $householdId)
            ->get()
            ->map(function (Resident $member): array {
                $name = $this->titleCase($this->personName($member));
                $relationship = trim((string) ($member->relationshipToHouseholdHead?->relationship_to_hh ?? ''));
                $age = $member->age();
                $detail = collect([$relationship, $age === null ? null : $age.' yrs'])->filter()->implode(' · ');

                return [
                    'resident_id' => (int) $member->resident_id,
                    'name' => $name,
                    'label' => $detail === '' ? $name : $name.' ('.$detail.')',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function storedAttributes(array $details, ?Resident $resident = null): array
    {
        $death = null;

        if ($details['date_of_death'] !== null || $details['place_of_death'] !== null || $details['cause_of_death'] !== null) {
            $death = [
                'ethnicity_id' => $this->resolveEthnicityId($resident, $details['ethnic_group'] ?? null),
                'date_of_death' => $details['date_of_death'],
                'place_of_death' => (string) ($details['place_of_death'] ?? ''),
                'cause_of_death' => (string) ($details['cause_of_death'] ?? ''),
            ];
        }

        $lowIncome = null;

        $assessment = $details['low_income_assessment'] ?? null;

        if (($details['include_income_amount'] ?? 0) === 1 || $details['resident_since_year'] !== null || $assessment !== null) {
            $since = $details['resident_since_year'] !== null
                ? sprintf('%04d-01-01', (int) $details['resident_since_year'])
                : null;
            $lowIncome = [
                'include_income_amount' => (int) ($details['include_income_amount'] ?? 0),
                'stated_income_amount' => $details['stated_income_amount'],
                'resident_since' => $since,
                'family_size' => $assessment['family_size'] ?? null,
                'annual_income' => $assessment !== null ? number_format($assessment['annual_income'], 2, '.', '') : null,
                'dependents' => $details['low_income_dependents'] ?? [],
            ];
        }

        return [
            'purpose_of_request' => $details['purpose_of_request'],
            'representative_name' => $details['representative_name'],
            'representative_relationship' => $details['representative_relationship'],
            'representative_pronouns' => $details['representative_pronouns'] ?? null,
            'representative_resident_id' => $details['representative_resident_id'] ?? null,
            'verifier_resident_id' => $details['verifier_resident_id'] ?? null,
            'verifier_id_type' => $details['verifier_id_type'] ?? null,
            'verifier_id_number' => $details['verifier_id_number'] ?? null,
            'verifier_letter_presented' => (int) ($details['verifier_letter_presented'] ?? 0),
            'death' => $death,
            'low_income' => $lowIncome,
            'solo_parent' => $details['solo_parent'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function soloParentDetails(array $input, bool $requireOfficials = false): array
    {
        $children = [];

        foreach (is_array($input['children'] ?? null) ? $input['children'] : [] as $child) {
            if (! is_array($child)) {
                continue;
            }

            $name = $this->blankToNull($child['child_name'] ?? null);
            $born = $this->blankToNull(isset($child['date_of_birth']) ? (string) $child['date_of_birth'] : null);

            if ($name === null || $born === null) {
                continue;
            }

            $children[] = [
                'child_name' => $this->titleCase($name),
                'date_of_birth' => Carbon::parse($born)->toDateString(),
            ];
        }

        $officials = $this->soloParentOfficialNames();

        if ($requireOfficials && ($officials['president_name'] === null || $officials['kagawad_name'] === null)) {
            $errors = [];

            if ($officials['president_name'] === null) {
                $errors['solo_parent_president_name'] = self::MISSING_SOLO_PARENT_PRESIDENT;
            }

            if ($officials['kagawad_name'] === null) {
                $errors['solo_parent_kagawad_name'] = self::MISSING_SOLO_PARENT_KAGAWAD;
            }

            throw ValidationException::withMessages($errors);
        }

        return [
            'circumstance' => $this->lowerText($input['solo_parent_circumstance'] ?? null) ?? '',
            'president_name_id' => $officials['president_name_id'],
            'president_name' => $officials['president_name'] ?? '',
            'president_address' => Str::squish((string) ($input['solo_parent_president_address'] ?? '')),
            'neighbor_name' => $this->titleCase((string) ($input['solo_parent_neighbor_name'] ?? '')),
            'neighbor_address' => Str::squish((string) ($input['solo_parent_neighbor_address'] ?? '')),
            'social_service_kagawad_id' => $officials['social_service_kagawad_id'],
            'kagawad_name' => $officials['kagawad_name'] ?? '',
            'supporting_document_id' => is_numeric($input['solo_parent_supporting_document_id'] ?? null) && (int) $input['solo_parent_supporting_document_id'] > 0
                ? (int) $input['solo_parent_supporting_document_id']
                : null,
            'children' => $children,
        ];
    }

    private function lowerText(mixed $value): ?string
    {
        $text = $this->blankToNull(is_string($value) ? $value : null);

        if ($text === null) {
            return null;
        }

        $lower = Str::of($text)->squish()->lower()->toString();

        return $lower === '' ? null : $lower;
    }

    private function deathDateText(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return '';
        }

        return Carbon::parse($value)
            ->timezone(config('app.timezone'))
            ->format('F j, Y');
    }

    private function logPrint(User $user, int $certificateId, string $signatureAudit): void
    {
        $this->auditLogRepository->log(
            performedByUserId: $user->user_id,
            actionId: Action::PRINT,
            recordId: $certificateId,
            description: 'Print certificate',
            oldValue: null,
            newValue: $this->clipAudit($signatureAudit, false),
            target: 'signature',
            entity: 'certificate',
        );
    }

    /**
     * @param  array{
     *     purpose_of_request: string,
     *     representative_name: ?string,
     *     representative_relationship: ?string,
     *     date_of_death: ?string,
     *     include_income_amount: int,
     *     stated_income_amount: ?string
     * }  $details
     */
    private function auditFieldChanges(Certificate $certificate, array $details, User $editor): void
    {
        foreach ($details as $field => $newValue) {
            if ($field === 'solo_parent' || is_array($newValue) || str_starts_with($field, 'low_income_')) {
                continue;
            }

            $old = $this->storedField($certificate, $field);
            $new = $this->normalizeAudit($field, $newValue);

            if ($old === $new) {
                continue;
            }

            $this->auditLogRepository->log(
                performedByUserId: $editor->user_id,
                actionId: Action::UPDATE,
                recordId: (int) $certificate->certificate_id,
                description: 'Update certificate',
                oldValue: $this->clipAudit($old, true),
                newValue: $this->clipAudit($new, false) ?? '(empty)',
                target: $field,
                entity: 'certificate',
            );
        }

        $this->auditSoloParent($certificate, is_array($details['solo_parent'] ?? null) ? $details['solo_parent'] : null, $editor);
    }

    /**
     * @param  array<string, mixed>|null  $soloParent
     */
    private function auditSoloParent(Certificate $certificate, ?array $soloParent, User $editor): void
    {
        $current = $certificate->soloParent;
        $pairs = [
            'circumstance' => [$current?->circumstance, $soloParent['circumstance'] ?? null],
            'president_name' => [$current?->president_name, $soloParent['president_name'] ?? null],
            'president_address' => [$current?->president_address, $soloParent['president_address'] ?? null],
            'neighbor_name' => [$current?->neighbor_name, $soloParent['neighbor_name'] ?? null],
            'neighbor_address' => [$current?->neighbor_address, $soloParent['neighbor_address'] ?? null],
            'kagawad_name' => [$current?->kagawad_name, $soloParent['kagawad_name'] ?? null],
        ];

        foreach ($pairs as $field => [$old, $new]) {
            $oldText = $this->blankToNull(is_string($old) ? $old : null);
            $newText = $this->blankToNull(is_string($new) ? $new : null);

            if ($oldText === $newText) {
                continue;
            }

            $this->auditLogRepository->log(
                performedByUserId: $editor->user_id,
                actionId: Action::UPDATE,
                recordId: (int) $certificate->certificate_id,
                description: 'Update certificate',
                oldValue: $this->clipAudit($oldText, true),
                newValue: $this->clipAudit($newText, false) ?? '(empty)',
                target: $field,
                entity: 'certificate',
            );
        }

        $oldChildren = $certificate->soloParentChildren
            ->map(fn ($child): string => trim($child->child_name.' '.($child->date_of_birth?->toDateString() ?? '')))
            ->implode('; ');
        $newChildren = collect($soloParent['children'] ?? [])
            ->map(fn (array $child): string => trim(($child['child_name'] ?? '').' '.($child['date_of_birth'] ?? '')))
            ->implode('; ');
        $oldChildren = $oldChildren === '' ? null : $oldChildren;
        $newChildren = $newChildren === '' ? null : $newChildren;

        if ($oldChildren === $newChildren) {
            return;
        }

        $this->auditLogRepository->log(
            performedByUserId: $editor->user_id,
            actionId: Action::UPDATE,
            recordId: (int) $certificate->certificate_id,
            description: 'Update certificate',
            oldValue: $this->clipAudit($oldChildren, true),
            newValue: $this->clipAudit($newChildren, false) ?? '(empty)',
            target: 'children',
            entity: 'certificate',
        );
    }

    private function storedField(Certificate $certificate, string $field): ?string
    {
        $value = $certificate->getAttribute($field);

        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        return $this->normalizeAudit($field, $value);
    }

    private function normalizeAudit(string $field, mixed $value): ?string
    {
        if ($value === null) {
            return $field === 'include_income_amount' ? '0' : null;
        }

        if ($field === 'include_income_amount') {
            return ((int) $value) === 1 ? '1' : '0';
        }

        if ($field === 'stated_income_amount') {
            return number_format((float) $value, 2, '.', '');
        }

        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function clipAudit(?string $value, bool $nullable): ?string
    {
        if ($value === null || $value === '') {
            return $nullable ? null : '(empty)';
        }

        $clipped = mb_strimwidth($value, 0, 45, '...');

        if ($clipped === '') {
            return $nullable ? null : '(empty)';
        }

        return $clipped;
    }

    private function assertSignatureAllowed(TypeOfCertificate $type, bool $attachSignature): void
    {
        if (! $attachSignature) {
            return;
        }

        $config = $this->typeConfig((int) $type->type_of_certificate_id);

        if (! (bool) ($config['allows_signature'] ?? false)) {
            throw ValidationException::withMessages([
                'attach_pb_signature' => 'Not available for this certificate type.',
            ]);
        }
    }

    /**
     * @return array{embed: bool, warnings: list<string>, audit: string}
     */
    private function signatureChoice(bool $attachSignature): array
    {
        if (! $attachSignature) {
            return [
                'embed' => false,
                'warnings' => [],
                'audit' => 'Without signature',
            ];
        }

        if (! $this->signatureIsAvailable()) {
            return [
                'embed' => false,
                'warnings' => [self::SIGNATURE_MISSING_WARNING],
                'audit' => 'Signature file missing',
            ];
        }

        return [
            'embed' => true,
            'warnings' => [],
            'audit' => 'With signature',
        ];
    }

    /**
     * @param  array{resident_name: ?string, address: ?string, requested_by: ?string}  $overrides
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function buildDocument(
        TypeOfCertificate $type,
        Resident $resident,
        string $purpose,
        CarbonInterface $issuedAt,
        array $overrides,
        bool $attachSignature,
        ?User $issuer,
        array $details = [],
        ?int $certificateId = null,
    ): array {
        $resident->loadMissing(['ethnicity', 'maritalStatus', 'nationality', 'sociocivic.soloParentStatus', 'sex']);
        $config = $this->typeConfig((int) $type->type_of_certificate_id) ?? [];
        $barangayName = $this->settingValue('barangay_name');
        $cityName = $this->settingValue('city_name');
        $residentName = $overrides['resident_name'] ?? $this->personName($resident);
        $address = $overrides['address'] ?? $this->address($resident, $barangayName, $cityName);
        $requester = $overrides['requested_by'] ?? $residentName;
        $logos = $this->logos();
        $issuerUser = $issuer?->loadMissing('personnel.position');
        $localIssued = $issuedAt->timezone(config('app.timezone'));

        $ownerName = $this->personName($resident);
        $representativeName = $this->blankToNull($details['representative_name'] ?? null);
        $relationship = $this->blankToNull($details['representative_relationship'] ?? null);
        $representativeSentence = null;

        if ($representativeName !== null && $relationship !== null) {
            $representativeSentence = 'This Certification was issued upon the request of {representative_name} to process the {certificate_type} of {representative_possessive} {relationship}, {owner_name}.';
        }

        $incomeAmount = $this->blankToNull(isset($details['stated_income_amount']) ? (string) $details['stated_income_amount'] : null);
        $includeIncome = (bool) ($details['include_income_amount'] ?? false);
        $soloParent = is_array($details['solo_parent'] ?? null) ? $details['solo_parent'] : null;
        $courtesy = $this->courtesy($resident, (string) ($details['stated_civil_status'] ?? ''));
        $civilStatus = (string) ($details['stated_civil_status'] ?? '');
        $yearsOld = $this->yearsOldPhrase($resident);

        $tokens = [
            'name' => mb_strtoupper($residentName, 'UTF-8'),
            'owner_name' => mb_strtoupper($ownerName, 'UTF-8'),
            'age_phrase' => $this->agePhrase($resident),
            'years_old' => $yearsOld,
            'years_of_age' => str_replace(['years old', 'year old'], ['years of age', 'year of age'], $yearsOld),
            'address' => $address,
            'pronoun' => $this->pronoun($resident),
            'subject_pronoun' => $this->subjectPronoun($resident),
            'possessive' => $this->possessivePronoun($resident),
            'requester' => mb_strtoupper($requester, 'UTF-8'),
            'purpose' => $purpose,
            'purpose_clause' => ($config['print_purpose'] ?? true) ? ' for '.$purpose : '',
            'issued_date' => $this->issuedDateText($issuedAt),
            'issued_on' => $localIssued->format('jS').' day of '.$localIssued->format('F').' '.$localIssued->format('Y'),
            'issued_on_comma' => $localIssued->format('jS').' day of '.$localIssued->format('F').', '.$localIssued->format('Y'),
            'issued_ordinal' => mb_strtoupper($localIssued->format('jS'), 'UTF-8'),
            'issued_month' => $localIssued->format('F'),
            'issued_year' => $localIssued->format('Y'),
            'barangay' => $barangayName,
            'barangay_short' => $this->barangayShort($barangayName),
            'city' => $cityName,
            'city_name' => $this->cityNameOnly($cityName),
            'city_of' => $this->cityOf($cityName),
            'representative_name' => mb_strtoupper($representativeName ?? '', 'UTF-8'),
            'representative_possessive' => $this->representativePronounSet($details['representative_pronouns'] ?? null)['possessive'],
            'certificate_type' => (string) $type->type_of_certificate,
            'relationship' => $relationship ?? '',
            'courtesy' => $courtesy,
            'nationality' => trim((string) ($resident->nationality?->nationality ?? 'Filipino')),
            'civil_status' => $civilStatus,
            'civil_status_lower' => $civilStatus === '' ? '' : mb_strtolower($civilStatus, 'UTF-8'),
            'resident_since' => isset($details['resident_since_year']) && $details['resident_since_year'] !== null
                ? (string) $details['resident_since_year']
                : '',
            'place_of_death' => (string) ($details['place_of_death'] ?? ''),
            'cause_of_death' => (string) ($details['cause_of_death'] ?? ''),
            'ethnic_group' => (string) ($details['ethnic_group'] ?? ''),
            'circumstance' => (string) ($soloParent['circumstance'] ?? ''),
            'income_words' => $incomeAmount !== null ? $this->amountInWords($incomeAmount) : '',
            'income_figure' => $incomeAmount !== null ? $this->amountFigure($incomeAmount) : '',
        ];

        $shared = [
            'header' => [
                'city_name' => $cityName,
                'barangay_name' => mb_strtoupper($barangayName, 'UTF-8'),
                'barangay_email' => $this->settingValue('barangay_email'),
                'barangay_contact_no' => $this->settingValue('barangay_contact_no'),
            ],
            'logos' => $logos['images'],
            'missing_logos' => $logos['missing'],
            'suggestions' => [
                'ethnic_group' => trim((string) ($resident->ethnicity?->ethnicity ?? '')),
                'stated_civil_status' => trim((string) ($resident->maritalStatus?->marital_status ?? '')),
                'solo_parent_circumstance' => $this->soloCircumstanceSuggestion($resident),
                'solo_parent_officials' => $this->kind($type) === 'solo_parent' ? $this->soloParentOfficialNames() : null,
                'household_children' => $this->kind($type) === 'solo_parent' ? $this->householdChildren($resident) : [],
                'household_members' => in_array($this->kind($type), ['low_income', 'low_income_amount'], true) ? $this->householdMembers($resident) : [],
            ],
            'fields' => [
                'resident_name' => $residentName,
                'address' => $address,
                'requested_by' => $requester,
                'purpose' => $purpose,
                'age_phrase' => $tokens['age_phrase'],
                'pronoun' => $tokens['pronoun'],
                'issued_date' => $tokens['issued_date'],
                'witness_date' => $localIssued->format('F j, Y'),
                'date_of_issue' => $localIssued->format('Y-m-d H:i:s'),
                'issuer_name' => $issuerUser instanceof User ? $this->issuerPrintName($issuerUser) : '',
                'issuer_position' => trim((string) ($issuerUser?->personnel?->position?->position_name ?? '')),
                'punong_barangay_name' => $this->resolvedPunongBarangayName($issuerUser),
                'witness_date_tight' => $localIssued->format('F j,Y'),
                'barangay_short' => $tokens['barangay_short'],
                'city' => $cityName,
            ],
            'allows_signature' => (bool) ($config['allows_signature'] ?? false),
            'signature_available' => $this->signatureIsAvailable(),
            'attach_pb_signature' => $attachSignature,
            'signature_data_uri' => $attachSignature ? $this->signatureDataUri() : null,
            'certificate_number' => $certificateId,
        ];

        $sheetConfigs = [$config];

        if (! empty($config['packet'])) {
            $oath = config('certificate_types.oath');
            $sheetConfigs[] = is_array($oath) ? $oath : [];
        }
        $sheets = [];

        foreach ($sheetConfigs as $index => $sheetConfig) {
            $sheets[] = array_merge($shared, $this->sheetContent(
                $sheetConfig,
                $tokens,
                $index === 0 ? $representativeSentence : null,
                $includeIncome && $index === 0,
                is_array($soloParent) ? $soloParent : [],
                $issuedAt,
                $relationship,
            ));
        }

        foreach ($sheets as $index => $sheet) {
            if (empty($sheet['exact'])) {
                continue;
            }

            $sheets[$index]['letterhead'] = $this->letterheadFor($sheet);
            $sheets[$index]['watermark'] = $this->watermarkLabel((string) ($sheet['header']['barangay_name'] ?? ''));
        }

        $document = $sheets[0];

        if (count($sheets) > 1) {
            $document['pages'] = $sheets;
        }

        return $document;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $tokens
     * @param  array<string, mixed>  $soloParent
     * @return array<string, mixed>
     */
    private function sheetContent(
        array $config,
        array $tokens,
        ?string $representativeSentence,
        bool $includeIncome,
        array $soloParent,
        CarbonInterface $issuedAt,
        ?string $relationship,
    ): array {
        $templates = $includeIncome && isset($config['paragraphs_with_amount'])
            ? $config['paragraphs_with_amount']
            : ($config['paragraphs'] ?? []);
        $paragraphs = [];
        $childrenAfter = null;
        $replacedRequest = false;

        foreach ($templates as $template) {
            $template = (string) $template;

            if (trim($template) === '{children_table}') {
                $childrenAfter = count($paragraphs);

                continue;
            }

            $isDeathRequest = trim($template) === '{death_request}';

            if ($isDeathRequest) {
                $asker = ($tokens['representative_name'] ?? '') !== ''
                    ? '**{representative_name}**'
                    : '**{requester}**';
                $relation = mb_strtolower($relationship ?? '');
                $template = $relation !== ''
                    ? "This Certification was issued upon the request of {$asker} to process the **DEATH** Certificate of {representative_possessive} {$relation} {owner_name}."
                    : "This Certification was issued upon the request of {$asker} to process the **DEATH** Certificate of {owner_name}.";
                $replacedRequest = true;
            }

            $flush = str_starts_with($template, '~');

            if ($flush) {
                $template = substr($template, 1);
            }

            $item = preg_match('/^\d+\./', ltrim($template)) === 1;

            if (! $isDeathRequest && $representativeSentence !== null && str_contains(mb_strtolower($template), 'issued upon the request')) {
                $replaced = preg_replace(
                    '/[^.]*issued upon the request[^.]*\./iu',
                    $representativeSentence,
                    $template,
                    1,
                );
                $template = is_string($replaced) ? $replaced : $template;
                $replacedRequest = true;
            } elseif ($representativeSentence !== null && ! $replacedRequest && preg_match('/^(Issued|Signed)\b/', $template) === 1) {
                $paragraphs[] = [
                    'flush' => false,
                    'parts' => $this->paragraphParts($representativeSentence, $tokens),
                ];
                $replacedRequest = true;
            }

            $paragraphs[] = [
                'flush' => $flush,
                'item' => $item,
                'parts' => $this->paragraphParts($template, $tokens),
            ];
        }

        if (! empty($config['body_bold'])) {
            foreach ($paragraphs as $index => $paragraph) {
                foreach ($paragraph['parts'] as $partIndex => $part) {
                    $paragraphs[$index]['parts'][$partIndex]['bold'] = true;
                }
            }
        }

        if ($representativeSentence !== null && ! $replacedRequest) {
            $paragraphs[] = [
                'flush' => false,
                'parts' => $this->paragraphParts($representativeSentence, $tokens),
            ];
        }

        $title = $includeIncome && isset($config['title_with_amount'])
            ? (string) $config['title_with_amount']
            : (string) ($config['title'] ?? '');
        $salutation = array_key_exists('salutation', $config)
            ? $config['salutation']
            : 'To Whom It May Concern:';

        if ($includeIncome && array_key_exists('salutation_with_amount', $config)) {
            $salutation = $config['salutation_with_amount'];
        }

        $signatureStyle = (string) ($config['signature'] ?? 'authority');
        $layout = (string) ($config['layout'] ?? '');

        return [
            'layout' => $layout,
            'exact' => in_array($layout, ['good_moral', 'low_income', 'jobseeker', 'oath'], true),
            'paper' => (string) ($config['paper'] ?? config('certificates.paper', 'legal')),
            'letterhead_variant' => (string) ($config['letterhead_variant'] ?? 'standard'),
            'issuer_upper' => (bool) ($config['issuer_upper'] ?? false),
            'officer_label' => (string) ($config['officer_label'] ?? 'Officer for the day'),
            'body_bold' => (bool) ($config['body_bold'] ?? false),
            'title' => mb_strtoupper($title, 'UTF-8'),
            'subtitle' => isset($config['subtitle']) ? (string) $config['subtitle'] : null,
            'office' => $config['office'] ?? null,
            'salutation' => $salutation,
            'revised_note' => $config['revised_note'] ?? null,
            'meta_right' => (bool) ($config['meta_right'] ?? false),
            'show_certificate_number' => (bool) ($config['show_certificate_number'] ?? false),
            'signature_style' => $signatureStyle,
            'show_stamp' => (bool) ($config['stamp'] ?? ($signatureStyle === 'authority')),
            'bold_issuer' => (bool) ($config['bold_issuer'] ?? false),
            'title_bold' => (bool) ($config['title_bold'] ?? true),
            'officer_line' => (bool) ($config['officer_line'] ?? true),
            'authority_line' => (string) ($config['authority_line'] ?? 'By The Authority of the Punong Barangay;'),
            'footer_split' => (bool) ($config['footer_split'] ?? false),
            'dense' => (bool) ($config['dense'] ?? false),
            'footer_notes' => array_values($config['footer_notes'] ?? []),
            'children_after' => $childrenAfter,
            'children' => $this->childRows($soloParent['children'] ?? [], $issuedAt),
            'affidavit' => $signatureStyle === 'affidavit' ? [
                'president_name' => (string) ($soloParent['president_name'] ?? ''),
                'president_address' => (string) ($soloParent['president_address'] ?? ''),
                'neighbor_name' => (string) ($soloParent['neighbor_name'] ?? ''),
                'neighbor_address' => (string) ($soloParent['neighbor_address'] ?? ''),
                'kagawad_name' => (string) ($soloParent['kagawad_name'] ?? ''),
            ] : null,
            'paragraphs' => $paragraphs,
        ];
    }

    /**
     * @param  array<string, string>  $tokens
     * @return list<array{text: string, bold: bool}>
     */
    private function paragraphParts(string $template, array $tokens): array
    {
        $pieces = preg_split('/(\*\*__.*?__\*\*|\*\*.*?\*\*|__.*?__|~~.*?~~)/us', $template, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$template];
        $parts = [];

        foreach ($pieces as $piece) {
            if ($piece === '') {
                continue;
            }

            $bold = false;
            $underline = false;
            $italic = false;

            if (str_starts_with($piece, '**__') && str_ends_with($piece, '__**') && strlen($piece) >= 8) {
                $bold = true;
                $underline = true;
                $piece = substr($piece, 4, -4);
            } else {
                $bold = str_starts_with($piece, '**') && str_ends_with($piece, '**');
                $underline = str_starts_with($piece, '__') && str_ends_with($piece, '__');
                $italic = str_starts_with($piece, '~~') && str_ends_with($piece, '~~');

                if ($bold || $underline || $italic) {
                    $piece = substr($piece, 2, -2);
                }
            }

            foreach ($this->fillTokens($piece, $tokens, $bold) as $part) {
                $part['bold'] = $part['bold'] || $bold;
                $part['italic'] = $italic;
                $part['underline'] = $underline;
                $parts[] = $part;
            }
        }

        return $this->emphasizeCertification($parts);
    }

    /**
     * @param  array<string, string>  $tokens
     * @return list<array{text: string, bold: bool, italic: bool, underline: bool}>
     */
    private function fillTokens(string $text, array $tokens, bool $alreadyBold): array
    {
        $boldKeys = $alreadyBold ? [] : ['name', 'owner_name', 'representative_name'];

        foreach ($tokens as $key => $value) {
            if (in_array($key, $boldKeys, true)) {
                continue;
            }

            $text = str_replace('{'.$key.'}', (string) $value, $text);
        }

        $parts = [['text' => $text, 'bold' => false, 'italic' => false, 'underline' => false]];

        foreach ($boldKeys as $key) {
            $next = [];

            foreach ($parts as $part) {
                if ($part['bold'] || ! str_contains($part['text'], '{'.$key.'}')) {
                    $next[] = $part;

                    continue;
                }

                $chunks = explode('{'.$key.'}', $part['text']);

                foreach ($chunks as $index => $chunk) {
                    if ($chunk !== '') {
                        $next[] = ['text' => $chunk, 'bold' => false, 'italic' => false, 'underline' => false];
                    }

                    if ($index < count($chunks) - 1) {
                        $next[] = ['text' => (string) ($tokens[$key] ?? ''), 'bold' => true, 'italic' => false, 'underline' => false];
                    }
                }
            }

            $parts = $next;
        }

        return $parts;
    }

    /**
     * @param  list<array{text: string, bold: bool}>  $parts
     * @return list<array{text: string, bold: bool}>
     */
    private function emphasizeCertification(array $parts): array
    {
        $emphasized = [];

        foreach ($parts as $part) {
            if ($part['bold'] || ! str_contains($part['text'], 'CERTIFICATION')) {
                $emphasized[] = $part;

                continue;
            }

            $pieces = preg_split('/(CERTIFICATION)/', $part['text'], -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];

            foreach ($pieces as $piece) {
                if ($piece === '') {
                    continue;
                }

                $emphasized[] = [
                    'text' => $piece,
                    'bold' => $piece === 'CERTIFICATION',
                    'italic' => (bool) ($part['italic'] ?? false),
                    'underline' => (bool) ($part['underline'] ?? false),
                ];
            }
        }

        return $emphasized;
    }

    private function personName(Resident $resident): string
    {
        return collect([
            $resident->first_name,
            $resident->middle_name,
            $resident->last_name,
            $resident->suffix,
        ])->map(fn (mixed $part) => trim((string) $part))->filter()->implode(' ');
    }

    /**
     * @return array{president_name: ?string, kagawad_name: ?string}
     */
    private function soloParentOfficialNames(): array
    {
        if ($this->soloParentOfficialNamesCache !== null) {
            return $this->soloParentOfficialNamesCache;
        }

        $presidentKey = mb_strtolower(PersonnelPosition::standardizeName(self::SOLO_PARENT_PRESIDENT_POSITION));
        $kagawadKey = mb_strtolower(PersonnelPosition::standardizeName(self::SOLO_PARENT_KAGAWAD_POSITION));
        $names = [
            'president_name' => null,
            'president_name_id' => null,
            'kagawad_name' => null,
            'social_service_kagawad_id' => null,
        ];

        $personnel = $this->barangayPersonnelRepository->findActiveByPositionNames([
            self::SOLO_PARENT_PRESIDENT_POSITION,
            self::SOLO_PARENT_KAGAWAD_POSITION,
        ]);

        foreach ($personnel as $person) {
            $position = mb_strtolower(PersonnelPosition::standardizeName((string) ($person->position?->position_name ?? '')));
            $printed = $this->personnelPrintName($person);

            if ($printed === '') {
                continue;
            }

            if ($position === $presidentKey && $names['president_name'] === null) {
                $names['president_name'] = $printed;
                $names['president_name_id'] = (int) $person->personnel_id;
            }

            if ($position === $kagawadKey && $names['kagawad_name'] === null) {
                $names['kagawad_name'] = $printed;
                $names['social_service_kagawad_id'] = (int) $person->personnel_id;
            }
        }

        return $this->soloParentOfficialNamesCache = $names;
    }

    private function personnelPrintName(BarangayPersonnel $personnel): string
    {
        $name = collect([
            $personnel->personnel_first_name,
            $personnel->personnel_middle_name,
            $personnel->personnel_last_name,
            $personnel->printedSuffix(),
        ])->map(fn (mixed $part) => trim((string) $part))->filter()->implode(' ');

        return $name === '' ? '' : $this->titleCase($name);
    }

    /**
     * @return list<array{resident_id: int, name: string, label: string, date_of_birth: ?string}>
     */
    private function householdChildren(Resident $resident): array
    {
        $householdId = (int) ($resident->household_id ?? 0);

        if ($householdId === 0) {
            return [];
        }

        return $this->residentRepository
            ->childrenInHousehold($householdId, (int) $resident->resident_id)
            ->map(function (Resident $child): array {
                $name = $this->personName($child);
                $relationship = trim((string) ($child->relationshipToHouseholdHead?->relationship_to_hh ?? ''));
                $born = $child->date_of_birth?->format('M j, Y');
                $detail = collect([$relationship, $born])->filter()->implode(' · ');

                return [
                    'resident_id' => (int) $child->resident_id,
                    'name' => $name,
                    'label' => $detail === '' ? $name : $name.' ('.$detail.')',
                    'date_of_birth' => $child->date_of_birth?->toDateString(),
                ];
            })
            ->all();
    }

    private function residentListName(Resident $resident): string
    {
        $last = trim((string) $resident->last_name);
        $rest = collect([
            $resident->first_name,
            $resident->middle_name,
            $resident->suffix,
        ])->map(fn (mixed $part) => trim((string) $part))->filter()->implode(' ');

        if ($last !== '' && $rest !== '') {
            return $last.', '.$rest;
        }

        return $last !== '' ? $last : $rest;
    }

    private function address(Resident $resident, string $barangayName, string $cityName): string
    {
        $houseLot = trim((string) ($resident->household?->house_number ?? ''));
        $street = trim((string) ($resident->household?->street?->street_name ?? ''));

        return collect([
            $houseLot !== '' ? $houseLot : null,
            $street !== '' ? $street : null,
            $barangayName !== '' ? $barangayName : null,
            $cityName !== '' ? $cityName : null,
        ])->filter()->implode(', ');
    }

    private function agePhrase(Resident $resident): string
    {
        $age = $resident->age();

        if ($age === null) {
            return 'of unknown age';
        }

        if ($age >= 18) {
            return 'of legal age';
        }

        return max(0, $age).' years old';
    }

    private function yearsOldPhrase(Resident $resident): string
    {
        $age = $resident->age();

        if ($age === null) {
            return 'of unknown age';
        }

        if ($age < 1) {
            $months = max(0, (int) ($resident->ageInMonths() ?? 0));

            return $months.'-month old';
        }

        return $age.' '.($age === 1 ? 'year old' : 'years old');
    }

    private function subjectPronoun(Resident $resident): string
    {
        $sex = mb_strtolower(trim((string) ($resident->sex?->sex ?? '')));

        return match ($sex) {
            'female' => 'she',
            'male' => 'he',
            default => 'they',
        };
    }

    private function courtesy(Resident $resident, string $civilStatus): string
    {
        $sex = mb_strtolower(trim((string) ($resident->sex?->sex ?? '')));
        $status = $civilStatus !== '' ? $civilStatus : (string) ($resident->maritalStatus?->marital_status ?? '');
        $married = str_contains(mb_strtolower($status), 'married');

        $title = match ($sex) {
            'male' => 'Mr.',
            'female' => $married ? 'Mrs.' : 'Ms.',
            default => '',
        };

        return $title === '' ? '' : $title.' ';
    }

    private function cityNameOnly(string $cityName): string
    {
        $city = trim($cityName);
        $city = preg_replace('/^city of\s+/iu', '', $city) ?? $city;
        $city = preg_replace('/\s+city$/iu', '', $city) ?? $city;

        return trim($city);
    }

    private function cityOf(string $cityName): string
    {
        $city = trim($cityName);

        if (preg_match('/^city of\s+/iu', $city) === 1) {
            return $city;
        }

        return 'City of '.$this->cityNameOnly($city);
    }

    private function soloCircumstanceSuggestion(Resident $resident): string
    {
        $status = trim((string) ($resident->sociocivic?->soloParentStatus?->solo_parent_status ?? ''));

        if ($status === '' || mb_strtolower($status) === 'non-solo parent') {
            return '';
        }

        return $status;
    }

    /**
     * @param  list<array{child_name?: string, date_of_birth?: string}>  $children
     * @return list<array{name: string, date_of_birth: string, age: string}>
     */
    private function childRows(array $children, CarbonInterface $issuedAt): array
    {
        $rows = [];

        foreach ($children as $child) {
            $born = $this->blankToNull($child['date_of_birth'] ?? null);

            if ($born === null) {
                continue;
            }

            $date = Carbon::parse($born);
            $years = $date->diff($issuedAt)->y;
            $age = $years >= 1
                ? $years.' '.($years === 1 ? 'Year Old' : 'Years Old')
                : max(0, $date->diff($issuedAt)->m).' Months Old';

            $rows[] = [
                'name' => mb_strtoupper((string) ($child['child_name'] ?? ''), 'UTF-8'),
                'date_of_birth' => $date->format('F j, Y'),
                'age' => $age,
            ];
        }

        return $rows;
    }

    private function amountFigure(string $amount): string
    {
        return str_replace(',', ', ', number_format((float) $amount, 2, '.', ','));
    }

    private function amountInWords(string $amount): string
    {
        $normalized = number_format((float) $amount, 2, '.', '');
        [$whole, $fraction] = explode('.', $normalized);
        $words = $this->wholeInWords((int) $whole);

        if ((int) $fraction === 0) {
            return $words;
        }

        return $words.' point '.$this->decimalWords((int) $fraction);
    }

    private function wholeInWords(int $number): string
    {
        if ($number === 0) {
            return 'zero';
        }

        $scales = ['', 'thousand', 'million', 'billion'];
        $groups = [];
        $remaining = $number;

        while ($remaining > 0) {
            $groups[] = $remaining % 1000;
            $remaining = intdiv($remaining, 1000);
        }

        $parts = [];

        for ($index = count($groups) - 1; $index >= 0; $index--) {
            if ($groups[$index] === 0) {
                continue;
            }

            $chunk = $this->underThousand($groups[$index]);
            $scale = $scales[$index] ?? '';
            $parts[] = trim($chunk.($scale !== '' ? ' '.$scale : ''));
        }

        if (count($parts) > 1 && ($groups[0] ?? 0) !== 0) {
            $last = array_pop($parts);

            return implode(' ', $parts).' and '.$last;
        }

        return implode(' ', $parts);
    }

    private function decimalWords(int $fraction): string
    {
        if (intdiv($fraction, 10) === 0) {
            return 'zero '.$this->underHundred($fraction);
        }

        return $this->underHundred($fraction);
    }

    private function underThousand(int $number): string
    {
        $words = [];

        if ($number >= 100) {
            $words[] = $this->underHundred(intdiv($number, 100)).' hundred';
            $number %= 100;
        }

        if ($number > 0) {
            $words[] = $this->underHundred($number);
        }

        return implode(' ', $words);
    }

    private function underHundred(int $number): string
    {
        $ones = [
            0 => 'zero', 1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five',
            6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten', 11 => 'eleven',
            12 => 'twelve', 13 => 'thirteen', 14 => 'fourteen', 15 => 'fifteen', 16 => 'sixteen',
            17 => 'seventeen', 18 => 'eighteen', 19 => 'nineteen',
        ];
        $tens = [2 => 'twenty', 3 => 'thirty', 4 => 'forty', 5 => 'fifty', 6 => 'sixty', 7 => 'seventy', 8 => 'eighty', 9 => 'ninety'];

        if ($number < 20) {
            return $ones[$number];
        }

        $ten = intdiv($number, 10);
        $one = $number % 10;

        return $tens[$ten].($one > 0 ? ' '.$ones[$one] : '');
    }

    private function pronoun(Resident $resident): string
    {
        $sex = mb_strtolower(trim((string) ($resident->sex?->sex ?? '')));

        return match ($sex) {
            'male' => 'him',
            'female' => 'her',
            default => 'them',
        };
    }

    /**
     * @return array{subject: string, object: string, possessive: string}
     */
    private function representativePronounSet(?string $stored): array
    {
        return match ($stored) {
            'she/her/hers' => ['subject' => 'she', 'object' => 'her', 'possessive' => 'her'],
            'they/them/their' => ['subject' => 'they', 'object' => 'them', 'possessive' => 'their'],
            default => ['subject' => 'he', 'object' => 'him', 'possessive' => 'his'],
        };
    }

    private function activePunongBarangay(): BarangayPersonnel
    {
        $captain = $this->barangayPersonnelRepository
            ->findActiveByPositionNames([PunongBarangayName::POSITION])
            ->first();

        if (! $captain instanceof BarangayPersonnel) {
            throw ValidationException::withMessages([
                'brgy_captain_id' => 'Register an active Punong Barangay in Barangay Personnel before issuing a certificate.',
            ]);
        }

        return $captain;
    }

    private function resolveEthnicityId(?Resident $resident, ?string $label): int
    {
        $resident?->loadMissing('ethnicity');
        $knownId = $resident?->ethnicity_id;

        if ($label === null || trim($label) === '') {
            if ($knownId !== null) {
                return (int) $knownId;
            }

            throw ValidationException::withMessages([
                'ethnic_group' => 'Ethnicity is required for a death certificate.',
            ]);
        }

        $match = Ethnicity::query()
            ->whereRaw('LOWER(ethnicity) = ?', [mb_strtolower(trim($label))])
            ->first();

        if ($match !== null) {
            return (int) $match->ethnicity_id;
        }

        if ($knownId !== null && strcasecmp((string) $resident?->ethnicity?->ethnicity, trim($label)) === 0) {
            return (int) $knownId;
        }

        throw ValidationException::withMessages([
            'ethnic_group' => 'Select an ethnicity that is already in the registry.',
        ]);
    }

    private function possessivePronoun(Resident $resident): string
    {
        $sex = mb_strtolower(trim((string) ($resident->sex?->sex ?? '')));

        return match ($sex) {
            'female' => 'her',
            'male' => 'his',
            default => 'their',
        };
    }

    private function issuedDateText(CarbonInterface $date): string
    {
        $local = $date->timezone(config('app.timezone'));

        return $local->format('jS').' day of '.$local->format('F').', '.$local->format('Y');
    }

    private function barangayShort(string $barangayName): string
    {
        $short = preg_replace('/^barangay\s+/iu', '', trim($barangayName));

        return trim(is_string($short) ? $short : $barangayName);
    }

    /**
     * @param  array<string, mixed>  $sheet
     * @return array{variant: string, lines: list<array{text: string, bold: bool, underline: bool}>}
     */
    private function letterheadFor(array $sheet): array
    {
        $header = is_array($sheet['header'] ?? null) ? $sheet['header'] : [];
        $city = trim((string) ($header['city_name'] ?? ''));
        $barangay = trim((string) ($header['barangay_name'] ?? ''));
        $email = trim((string) ($header['barangay_email'] ?? ''));
        $phone = trim((string) ($header['barangay_contact_no'] ?? ''));
        $variant = (string) ($sheet['letterhead_variant'] ?? 'standard');

        if ($variant === 'punong') {
            return [
                'variant' => 'punong',
                'lines' => [
                    ['text' => 'Republic of the Philippines', 'bold' => false, 'underline' => false],
                    ['text' => $this->cityOf($city), 'bold' => false, 'underline' => false],
                    ['text' => $this->watermarkLabel($barangay), 'bold' => true, 'underline' => false],
                    ['text' => 'Email address: '.$email, 'bold' => false, 'underline' => true],
                    ['text' => 'Landline number: '.$phone, 'bold' => false, 'underline' => true],
                ],
            ];
        }

        return [
            'variant' => 'standard',
            'lines' => [
                ['text' => 'Republic of the Philippines', 'bold' => true, 'underline' => false],
                ['text' => $city, 'bold' => true, 'underline' => false],
                ['text' => mb_strtoupper($barangay, 'UTF-8'), 'bold' => true, 'underline' => false],
                ['text' => 'Official email address: '.$email, 'bold' => false, 'underline' => true],
                ['text' => 'Tel. No. '.$phone, 'bold' => false, 'underline' => true],
            ],
        ];
    }

    private function watermarkLabel(string $barangayName): string
    {
        return mb_strtoupper(trim($this->barangayShort($barangayName).' Barangay'), 'UTF-8');
    }

    private function resolvedPunongBarangayName(?User $issuer): string
    {
        if ($issuer instanceof User) {
            $this->punongBarangayName->alignSettingWithPersonnel($issuer);
        }

        return mb_strtoupper($this->punongBarangayName->displayName(), 'UTF-8');
    }

    /**
     * @return array{regular: string, bold: string, italic: string, bold_italic: string, georgia: string, georgia_bold: string, times_italic: string, times_bold_italic: string}
     */
    private function arialFontSources(): array
    {
        $faces = [
            'regular' => ['arial.ttf', 'Arial.ttf'],
            'bold' => ['arialbd.ttf', 'Arial_Bold.ttf'],
            'italic' => ['ariali.ttf', 'Arial_Italic.ttf'],
            'bold_italic' => ['arialbi.ttf', 'Arial_Bold_Italic.ttf'],
            'georgia' => ['georgia.ttf'],
            'georgia_bold' => ['georgiab.ttf'],
            'times_italic' => ['timesi.ttf'],
            'times_bold_italic' => ['timesbi.ttf'],
        ];
        $directories = [
            'C:/Windows/Fonts',
            '/usr/share/fonts/truetype/msttcorefonts',
        ];
        $resolved = [
            'regular' => '',
            'bold' => '',
            'italic' => '',
            'bold_italic' => '',
            'georgia' => '',
            'georgia_bold' => '',
            'times_italic' => '',
            'times_bold_italic' => '',
        ];

        foreach ($faces as $style => $names) {
            foreach ($directories as $directory) {
                foreach ($names as $name) {
                    $path = $directory.'/'.$name;

                    if (! is_file($path)) {
                        continue;
                    }

                    $real = realpath($path);
                    $resolved[$style] = str_replace('\\', '/', $real !== false ? $real : $path);

                    break 2;
                }
            }
        }

        return $resolved;
    }

    private function settingValue(string $key): string
    {
        return trim((string) ($this->settingRepository->findByKey($key)?->setting_value ?? ''));
    }

    /**
     * @return array{images: array<string, ?string>, missing: list<string>}
     */
    private function logos(): array
    {
        $images = [];
        $missing = [];

        foreach (config('certificates.logos', []) as $key => $filename) {
            $path = resource_path('certificates/logos/'.$filename);

            if (! is_file($path)) {
                $images[$key] = null;
                $missing[] = (string) $filename;

                continue;
            }

            $image = $this->dataUri($path);
            $images[$key] = $image;

            if ($image === null) {
                $missing[] = (string) $filename;
            }
        }

        return [
            'images' => $images,
            'missing' => $missing,
        ];
    }

    private function signatureDataUri(): ?string
    {
        $path = $this->availableSignaturePath();

        if ($path === null) {
            return null;
        }

        return $this->dataUri(Storage::disk((string) config('certificates.signature_disk'))->path($path));
    }

    private function availableSignaturePath(): ?string
    {
        $relative = (string) config('certificates.signature_path');
        $setting = trim($this->settingValue('punong_barangay_signature'));
        $disk = (string) config('certificates.signature_disk');

        if ($setting === '' || $setting !== $relative || ! Storage::disk($disk)->exists($relative)) {
            return null;
        }

        return $relative;
    }

    private function dataUri(string $absolutePath): ?string
    {
        if (! is_file($absolutePath) || filesize($absolutePath) > 1_500_000) {
            return null;
        }

        $contents = file_get_contents($absolutePath);

        if ($contents === false) {
            return null;
        }

        $mime = mime_content_type($absolutePath) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode($contents);
    }

    private function issuerHistoryName(?User $user): string
    {
        if (! $user instanceof User) {
            return '';
        }

        $personnel = $user->personnel;

        if ($personnel !== null) {
            $last = trim((string) $personnel->personnel_last_name);
            $first = trim((string) $personnel->personnel_first_name);

            if ($last !== '' && $first !== '') {
                return $last.', '.$first;
            }

            if ($last !== '' || $first !== '') {
                return $last !== '' ? $last : $first;
            }
        }

        return User::formatForDisplay((string) $user->username);
    }

    private function issuerBlock(?User $issuer): ?string
    {
        if ($issuer instanceof User && $issuer->personnel_id !== null && $issuer->personnel !== null) {
            return null;
        }

        return 'Your account has no linked personnel record, so it cannot issue a certificate.';
    }

    private function issuerPrintName(User $user): string
    {
        $personnel = $user->personnel;

        if ($personnel === null) {
            return '';
        }

        $name = collect([
            $personnel->personnel_first_name,
            $personnel->personnel_middle_name,
            $personnel->personnel_last_name,
            $personnel->printedSuffix(),
        ])->map(fn (mixed $part) => trim((string) $part))->filter()->implode(' ');

        return $name !== '' ? $name : '';
    }
}
