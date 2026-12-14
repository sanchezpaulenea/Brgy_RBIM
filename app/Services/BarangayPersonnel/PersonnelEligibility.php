<?php

namespace App\Services\BarangayPersonnel;

use App\Models\ResidentManagement\Demographic\Resident;
use App\Models\ResidentManagement\Demographic\ResidentStatus;
use App\Models\ResidentManagement\Migration\Migration;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Who may be registered as barangay personnel. Personnel are picked from
 * the registered residents:
 *
 * - General: 18 or older, verified, Filipino citizen, registered voter of
 *   this barangay, and living in the barangay for at least 1 year.
 * - SK officials: 15 to 21 years old, registered (SK) voter of this
 *   barangay, and living in the barangay for at least 1 year.
 */
class PersonnelEligibility
{
    public const ADULT_AGE = 18;

    public const SK_MIN_AGE = 15;

    public const SK_MAX_AGE = 21;

    public const MIN_RESIDENCY_YEARS = 1;

    public static function isSkPosition(?string $positionName): bool
    {
        $name = mb_strtolower(trim((string) $positionName));

        return $name !== '' && (preg_match('/\bsk\b/u', $name) === 1 || str_contains($name, 'sangguniang kabataan'));
    }

    /**
     * @return array{
     *     resident_id: int,
     *     name: string,
     *     age: ?int,
     *     is_verified: bool,
     *     nationality: ?string,
     *     registered_barangay_voter: ?string,
     *     is_local_voter: bool,
     *     resident_since: ?string,
     *     general_issues: list<string>,
     *     sk_issues: list<string>
     * }
     */
    public function assess(Resident $resident): array
    {
        $resident->loadMissing(['nationality', 'status']);

        $age = $resident->age();
        $nationality = $resident->nationality?->nationality;
        $voterBarangay = $this->registeredBarangay((int) $resident->resident_id);
        $isLocalVoter = $voterBarangay !== null && $this->isLocalBarangay($voterBarangay);
        $since = $this->residentSince((int) $resident->resident_id);
        $isActive = (int) $resident->resident_status_id === ResidentStatus::ACTIVE;

        $common = [];

        if (! $isActive) {
            $common[] = 'The resident is not Active.';
        }

        if ($since === null) {
            $common[] = 'No Migration record, so the 1 year residency cannot be checked.';
        } elseif ($since->greaterThan(Carbon::today()->subYears(self::MIN_RESIDENCY_YEARS))) {
            $common[] = 'Must have lived in the barangay for at least 1 year.';
        }

        $general = $common;

        if ($age === null || $age < self::ADULT_AGE) {
            $general[] = 'Must be 18 years old or above.';
        }

        if (! $resident->isVerified()) {
            $general[] = 'Must be a verified resident.';
        }

        if (mb_strtolower(trim((string) $nationality)) !== 'filipino') {
            $general[] = 'Must be a Filipino citizen.';
        }

        if (! $isLocalVoter) {
            $general[] = 'Must be a registered voter of '.$this->barangayName().'.';
        }

        $sk = $common;

        if ($age === null || $age < self::SK_MIN_AGE || $age > self::SK_MAX_AGE) {
            $sk[] = 'SK officials must be 15 to 21 years old.';
        }

        if (! $isLocalVoter) {
            $sk[] = 'SK officials must be registered SK voters of '.$this->barangayName().'.';
        }

        return [
            'resident_id' => (int) $resident->resident_id,
            'name' => trim(implode(' ', array_filter([
                $resident->first_name,
                $resident->middle_name,
                $resident->last_name,
                $resident->suffix,
            ]))),
            'age' => $age,
            'is_verified' => $resident->isVerified(),
            'nationality' => $nationality,
            'registered_barangay_voter' => $voterBarangay,
            'is_local_voter' => $isLocalVoter,
            'resident_since' => $since?->toDateString(),
            'general_issues' => array_values(array_unique($general)),
            'sk_issues' => array_values(array_unique($sk)),
        ];
    }

    /**
     * @return list<string>
     */
    public function issuesFor(Resident $resident, ?string $positionName): array
    {
        $assessment = $this->assess($resident);

        return self::isSkPosition($positionName) ? $assessment['sk_issues'] : $assessment['general_issues'];
    }

    private function registeredBarangay(int $residentId): ?string
    {
        $value = DB::table('sociocivic')
            ->where('resident_id', $residentId)
            ->orderByDesc('sociocivic_id')
            ->value('registered_barangay_voter');
        $value = trim((string) $value);

        return $value === '' || in_array(mb_strtolower($value), ['no', 'n/a', 'none'], true) ? null : $value;
    }

    private function isLocalBarangay(string $name): bool
    {
        return $this->comparable($name) === $this->comparable($this->barangayName());
    }

    private function comparable(string $name): string
    {
        $value = mb_strtolower(trim($name));
        $value = preg_replace('/^(brgy\.?|barangay)\s+/u', '', $value) ?? $value;

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private function barangayName(): string
    {
        $value = trim((string) DB::table('system_setting')->where('setting_key', 'barangay_name')->value('setting_value'));

        return $value !== '' ? $value : 'Barangay Happy Hallow';
    }

    /**
     * Date the resident began living in the barangay: the Migration
     * record's date of transfer (the birth date for since-birth residents).
     */
    private function residentSince(int $residentId): ?Carbon
    {
        $migration = Migration::query()
            ->where('resident_id', $residentId)
            ->orderByDesc('migration_id')
            ->first();

        $date = $migration?->date_of_transfer_in_brgy;

        return $date === null ? null : Carbon::instance($date)->startOfDay();
    }
}
