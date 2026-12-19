<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\MathUtil;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MathUtilTest extends TestCase
{
    #[Test]
    public function test_divide_returns_exact_quotient_for_terminating_division(): void
    {
        $quotient = MathUtil::divide('10', '4');

        $this->assertSame('2.50000000000000000000', $quotient->__toString());
    }

    #[Test]
    public function test_divide_truncates_repeating_quotient_to_twenty_decimal_places(): void
    {
        $quotient = MathUtil::divide('1', '3');

        $this->assertSame('0.33333333333333333333', $quotient->__toString());
    }

    #[Test]
    public function test_divide_truncates_towards_zero_instead_of_rounding_up(): void
    {
        $quotient = MathUtil::divide('2', '3');

        $this->assertSame('0.66666666666666666666', $quotient->__toString());
    }

    #[Test]
    public function test_divide_truncates_towards_zero_for_negative_quotients(): void
    {
        $quotient = MathUtil::divide('-2', '3');

        $this->assertSame('-0.66666666666666666666', $quotient->__toString());
    }

    #[Test]
    public function test_divide_returns_zero_when_divisor_is_zero(): void
    {
        $quotient = MathUtil::divide('100', '0');

        $this->assertTrue($quotient->isZero());
    }

    #[Test]
    public function test_divide_accepts_integer_and_big_decimal_operands(): void
    {
        $quotient = MathUtil::divide(BigDecimal::of('7.5'), 3);

        $this->assertSame('2.50000000000000000000', $quotient->__toString());
    }

    #[Test]
    public function test_divide_preserves_precision_beyond_float_range(): void
    {
        $quotient = MathUtil::divide('0.1', '3');

        $this->assertSame('0.03333333333333333333', $quotient->__toString());
    }
}
