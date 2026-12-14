<?php

namespace Tests\Unit\Certificate;

use App\Support\CertificateRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CertificateRulesTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function facts(array $overrides = []): array
    {
        return array_merge([
            'kind' => 'residency',
            'status' => 'Active',
            'age' => 30,
            'nationality' => 'Filipino',
            'has_migration' => true,
            'is_transient' => false,
            'has_economic' => true,
            'source_of_income' => 'Others',
            'work_status' => null,
            'monthly_income' => null,
        ], $overrides);
    }

    public function test_active_adult_with_records_is_ready(): void
    {
        $result = CertificateRules::evaluate($this->facts());

        $this->assertTrue($result['eligible']);
        $this->assertSame([], $result['missing_records']);
        $this->assertFalse($result['requires_representative']);
        $this->assertFalse($result['requires_verifier']);
    }

    public function test_inactive_status_blocks_every_kind_but_death(): void
    {
        $result = CertificateRules::evaluate($this->facts(['status' => 'Moved Out', 'kind' => 'good_moral']));

        $this->assertFalse($result['eligible']);
        $this->assertSame('Resident status is Moved Out.', $result['reason']);
    }

    public function test_only_verified_residents_can_request_certificates(): void
    {
        $result = CertificateRules::evaluate($this->facts(['is_verified' => false]));

        $this->assertFalse($result['eligible']);
        $this->assertSame(CertificateRules::NOT_VERIFIED_REASON, $result['reason']);

        // The deceased owner of a Death Certificate cannot be verified anymore.
        $death = CertificateRules::evaluate($this->facts(['status' => 'Deceased', 'kind' => 'death', 'is_verified' => false]));
        $this->assertTrue($death['eligible']);
    }

    public function test_death_certificate_only_for_deceased(): void
    {
        $this->assertFalse(CertificateRules::evaluate($this->facts(['kind' => 'death']))['eligible']);
        $this->assertFalse(CertificateRules::evaluate($this->facts(['status' => 'Deceased', 'kind' => 'clearance']))['eligible']);

        $death = CertificateRules::evaluate($this->facts(['status' => 'Deceased', 'kind' => 'death', 'has_migration' => false, 'is_transient' => true]));
        $this->assertTrue($death['eligible']);
        $this->assertSame([], $death['missing_records']);
        $this->assertFalse($death['requires_verifier']);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function requiredRecords(): array
    {
        return [
            'residency' => ['residency', ['migration']],
            'clearance' => ['clearance', ['migration']],
            'ftjs' => ['first_time_job_seeker', ['migration']],
            'low income' => ['low_income', ['migration', 'economic']],
            'low income amount' => ['low_income_amount', ['migration', 'economic']],
            'good moral' => ['good_moral', []],
            'solo parent' => ['solo_parent', []],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('requiredRecords')]
    public function test_missing_records_per_kind(string $kind, array $expected): void
    {
        $result = CertificateRules::evaluate($this->facts([
            'kind' => $kind,
            'has_migration' => false,
            'has_economic' => false,
        ]));

        $this->assertTrue($result['eligible']);
        $this->assertSame($expected, $result['missing_records']);
    }

    public function test_minor_needs_representative_for_residency_and_clearance_only(): void
    {
        foreach (['residency', 'clearance'] as $kind) {
            $result = CertificateRules::evaluate($this->facts(['kind' => $kind, 'age' => 17]));
            $this->assertTrue($result['requires_representative'], $kind);
        }

        $this->assertFalse(CertificateRules::evaluate($this->facts(['kind' => 'good_moral', 'age' => 17]))['requires_representative']);
        $this->assertFalse(CertificateRules::evaluate($this->facts(['kind' => 'residency', 'age' => 18]))['requires_representative']);
    }

    public function test_death_certificate_always_needs_representative(): void
    {
        $result = CertificateRules::evaluate($this->facts(['kind' => 'death', 'status' => 'Deceased', 'age' => 70]));

        $this->assertTrue($result['eligible']);
        $this->assertTrue($result['requires_representative']);
    }

    public function test_transient_needs_verifier_on_every_kind_except_death(): void
    {
        foreach (['residency', 'clearance', 'first_time_job_seeker', 'low_income', 'low_income_amount', 'good_moral', 'solo_parent'] as $kind) {
            $result = CertificateRules::evaluate($this->facts(['kind' => $kind, 'is_transient' => true]));

            $this->assertTrue($result['eligible'], $kind);
            $this->assertTrue($result['requires_verifier'], $kind);
        }
    }

    public function test_ftjs_age_and_citizenship(): void
    {
        $young = CertificateRules::evaluate($this->facts(['kind' => 'first_time_job_seeker', 'age' => 14]));
        $this->assertFalse($young['eligible']);

        // Missing birth date or nationality is asked for, not blocked.
        $unknown = CertificateRules::evaluate($this->facts(['kind' => 'first_time_job_seeker', 'age' => null]));
        $this->assertTrue($unknown['eligible']);
        $this->assertContains('demographics', $unknown['missing_records']);

        $noNationality = CertificateRules::evaluate($this->facts(['kind' => 'first_time_job_seeker', 'nationality' => null]));
        $this->assertTrue($noNationality['eligible']);
        $this->assertContains('demographics', $noNationality['missing_records']);

        $foreign = CertificateRules::evaluate($this->facts(['kind' => 'first_time_job_seeker', 'nationality' => 'Korean']));
        $this->assertFalse($foreign['eligible']);

        $ok = CertificateRules::evaluate($this->facts(['kind' => 'first_time_job_seeker', 'age' => 15]));
        $this->assertTrue($ok['eligible']);
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function jobCases(): array
    {
        return [
            'employment source' => [['source_of_income' => 'Employment'], false],
            'business source' => [['source_of_income' => 'Business'], false],
            'work status set' => [['work_status' => 'Casual Work'], false],
            'income above zero' => [['monthly_income' => '1500.00'], false],
            'remittance only' => [['source_of_income' => 'Remittance'], true],
            'investments only' => [['source_of_income' => 'Investments'], true],
            'others, not applicable' => [['source_of_income' => 'Others', 'work_status' => 'Not Applicable', 'monthly_income' => '0.00'], true],
        ];
    }

    /**
     * @param  array<string, mixed>  $economic
     */
    #[DataProvider('jobCases')]
    public function test_ftjs_job_or_income_source(array $economic, bool $eligible): void
    {
        $result = CertificateRules::evaluate($this->facts(['kind' => 'first_time_job_seeker', ...$economic]));

        $this->assertSame($eligible, $result['eligible']);
    }
}
