<?php

namespace Tests\Unit;

use App\Services\LowIncomeService;
use PHPUnit\Framework\TestCase;

class LowIncomeServiceTest extends TestCase
{
    public function test_threshold_is_scaled_to_the_applicant_family_size(): void
    {
        // 351,210 for a family of 5; the applicant plus 2 dependents is a family of 3.
        $result = LowIncomeService::assess(15000, 2, 351210, 5);

        $this->assertSame(3, $result['family_size']);
        $this->assertSame(180000.0, $result['annual_income']);
        $this->assertSame(210726.0, $result['family_threshold']);
        $this->assertTrue($result['within_bracket']);
    }

    public function test_income_at_or_above_the_family_threshold_is_outside_the_bracket(): void
    {
        $this->assertFalse(LowIncomeService::assess(20000, 2, 351210, 5)['within_bracket']);
        $this->assertFalse(LowIncomeService::assess(17560.5, 2, 351210, 5)['within_bracket']);
    }

    public function test_no_income_and_no_dependents(): void
    {
        $result = LowIncomeService::assess(null, 0, 351210, 5);

        $this->assertSame(1, $result['family_size']);
        $this->assertSame(0.0, $result['annual_income']);
        $this->assertSame(70242.0, $result['family_threshold']);
        $this->assertTrue($result['within_bracket']);
    }
}
