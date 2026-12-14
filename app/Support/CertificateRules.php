<?php

namespace App\Support;

/**
 * Issuance rules per certificate kind, from the "Additional System Automation"
 * spec. Pure: the caller gathers the resident facts, so the rules can be
 * tested without a database.
 *
 * - eligible = false is a hard block (the resident cannot be selected).
 * - missing_records lists profiling sections that must be saved first.
 * - requires_representative: a minor needs a representative for this kind.
 * - requires_verifier: a transient needs a household or clan verifier with
 *   an ID and a signed letter.
 */
final class CertificateRules
{
    public const MIGRATION_REQUIRED = ['residency', 'clearance', 'first_time_job_seeker', 'low_income', 'low_income_amount'];

    /** FTJS does not need an Economic record; when one exists it is still checked for a job or income. */
    public const ECONOMIC_REQUIRED = ['low_income', 'low_income_amount'];

    public const NOT_VERIFIED_REASON = 'Only verified residents can request certificates. Verify the resident from their profile first.';

    public const MINOR_NEEDS_REPRESENTATIVE = ['residency', 'clearance'];

    public const ADULT_AGE = 18;

    public const FTJS_MIN_AGE = 15;

    /** Income sources that count as an existing job or income for FTJS. */
    public const JOB_INCOME_SOURCES = ['employment', 'business'];

    /**
     * @param  array{
     *     kind: ?string,
     *     status: string,
     *     age: ?int,
     *     nationality: ?string,
     *     has_migration: bool,
     *     is_transient: bool,
     *     has_economic: bool,
     *     is_verified?: bool,
     *     source_of_income?: ?string,
     *     work_status?: ?string,
     *     monthly_income?: mixed
     * }  $facts
     * @return array{
     *     eligible: bool,
     *     reason: ?string,
     *     missing_records: list<string>,
     *     requires_representative: bool,
     *     requires_verifier: bool,
     *     is_minor: bool,
     *     is_transient: bool
     * }
     */
    public static function evaluate(array $facts): array
    {
        $kind = $facts['kind'] ?? null;
        $status = mb_strtolower(trim($facts['status']));
        $age = $facts['age'];
        $isMinor = $age !== null && $age < self::ADULT_AGE;
        $isDeceased = $status === 'deceased';
        $isDeath = $kind === 'death';

        if ($isDeceased && ! $isDeath) {
            return self::blocked('A deceased resident can only be issued a Death Certificate.', $isMinor);
        }

        if ($isDeath && ! $isDeceased) {
            return self::blocked('A Death Certificate can only be issued when the resident status is Deceased.', $isMinor);
        }

        if ($isDeath) {
            // A death certificate is always requested by a representative.
            return self::result(true, null, [], true, false, $isMinor, false);
        }

        if ($status !== 'active') {
            $label = trim($facts['status']) !== '' ? trim($facts['status']) : 'unknown';

            return self::blocked("Resident status is {$label}.", $isMinor);
        }

        // Every certificate except a Death Certificate needs a verified resident.
        if (! ($facts['is_verified'] ?? true)) {
            return self::blocked(self::NOT_VERIFIED_REASON, $isMinor);
        }

        $missing = [];

        if ($kind === 'first_time_job_seeker') {
            $nationality = mb_strtolower(trim((string) ($facts['nationality'] ?? '')));

            // Missing birth date or nationality is filled in from the
            // certificate form, so it is not a hard block.
            if ($age === null || $nationality === '') {
                $missing[] = 'demographics';
            }

            if ($age !== null && $age < self::FTJS_MIN_AGE) {
                return self::blocked('A First Time Job Seeker certificate is only for residents 15 years old and above.', $isMinor);
            }

            if ($nationality !== '' && $nationality !== 'filipino') {
                return self::blocked('A First Time Job Seeker certificate is only for Filipino citizens.', $isMinor);
            }

            if ($facts['has_economic'] && self::hasJobOrIncome($facts)) {
                return self::blocked('The Economic record shows an existing job or income source, so the resident is not a first time job seeker.', $isMinor);
            }
        }

        if (in_array($kind, self::MIGRATION_REQUIRED, true) && ! $facts['has_migration']) {
            $missing[] = 'migration';
        }

        if (in_array($kind, self::ECONOMIC_REQUIRED, true) && ! $facts['has_economic']) {
            $missing[] = 'economic';
        }

        $requiresRepresentative = $isMinor && in_array($kind, self::MINOR_NEEDS_REPRESENTATIVE, true);
        $isTransient = $facts['has_migration'] && $facts['is_transient'];

        return self::result(true, null, $missing, $requiresRepresentative, $isTransient, $isMinor, $isTransient);
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public static function hasJobOrIncome(array $facts): bool
    {
        $income = $facts['monthly_income'] ?? null;

        if (is_numeric($income) && (float) $income > 0) {
            return true;
        }

        $source = mb_strtolower(trim((string) ($facts['source_of_income'] ?? '')));

        if (in_array($source, self::JOB_INCOME_SOURCES, true)) {
            return true;
        }

        $work = mb_strtolower(trim((string) ($facts['work_status'] ?? '')));

        return $work !== '' && $work !== 'not applicable';
    }

    /**
     * @return array{eligible: bool, reason: ?string, missing_records: list<string>, requires_representative: bool, requires_verifier: bool, is_minor: bool, is_transient: bool}
     */
    private static function blocked(string $reason, bool $isMinor): array
    {
        return self::result(false, $reason, [], false, false, $isMinor, false);
    }

    /**
     * @param  list<string>  $missing
     * @return array{eligible: bool, reason: ?string, missing_records: list<string>, requires_representative: bool, requires_verifier: bool, is_minor: bool, is_transient: bool}
     */
    private static function result(bool $eligible, ?string $reason, array $missing, bool $representative, bool $verifier, bool $isMinor, bool $isTransient): array
    {
        return [
            'eligible' => $eligible,
            'reason' => $reason,
            'missing_records' => $missing,
            'requires_representative' => $representative,
            'requires_verifier' => $verifier,
            'is_minor' => $isMinor,
            'is_transient' => $isTransient,
        ];
    }
}
