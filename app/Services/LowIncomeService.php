<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Low Income certificate assessment. Settings hold one annual income
 * threshold for a family of a given size (PHP 351,210 for a family of 5).
 * The applicant's family is the applicant plus their dependents, and the
 * threshold is scaled to that size: a family of 3 gets 351,210 / 5 x 3.
 * The applicant's monthly income times 12 is compared with it.
 */
class LowIncomeService
{
    public const DEFAULT_ANNUAL_THRESHOLD = 351210;

    public const DEFAULT_FAMILY_SIZE = 5;

    public const MAX_DEPENDENTS = 20;

    public function annualThreshold(): float
    {
        $value = preg_replace('/[^0-9.]/', '', $this->setting('low_income_annual_threshold')) ?? '';

        return $value === '' || (float) $value <= 0 ? (float) self::DEFAULT_ANNUAL_THRESHOLD : (float) $value;
    }

    public function familySize(): int
    {
        $value = (int) $this->setting('low_income_family_size');

        return $value > 0 ? $value : self::DEFAULT_FAMILY_SIZE;
    }

    /**
     * @return array{monthly_income: float, annual_income: float, dependents: int, family_size: int, settings_threshold: float, settings_family_size: int, family_threshold: float, within_bracket: bool}
     */
    public function assessFor(?float $monthlyIncome, int $dependents): array
    {
        return self::assess($monthlyIncome, $dependents, $this->annualThreshold(), $this->familySize());
    }

    /**
     * @return array{monthly_income: float, annual_income: float, dependents: int, family_size: int, settings_threshold: float, settings_family_size: int, family_threshold: float, within_bracket: bool}
     */
    public static function assess(?float $monthlyIncome, int $dependents, float $annualThreshold, int $thresholdFamilySize): array
    {
        $monthly = round(max(0.0, (float) $monthlyIncome), 2);
        $annual = round($monthly * 12, 2);
        $dependents = max(0, $dependents);
        $familySize = 1 + $dependents;
        $familyThreshold = round($annualThreshold * $familySize / max(1, $thresholdFamilySize), 2);

        return [
            'monthly_income' => $monthly,
            'annual_income' => $annual,
            'dependents' => $dependents,
            'family_size' => $familySize,
            'settings_threshold' => round($annualThreshold, 2),
            'settings_family_size' => max(1, $thresholdFamilySize),
            'family_threshold' => $familyThreshold,
            // The certificate says the family income is "less than" the threshold.
            'within_bracket' => $annual < $familyThreshold,
        ];
    }

    private function setting(string $key): string
    {
        $value = DB::table('system_setting')->where('setting_key', $key)->value('setting_value');

        return is_string($value) ? trim($value) : '';
    }
}
