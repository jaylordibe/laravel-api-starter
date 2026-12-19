<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Casts\BigDecimalCast;
use App\Models\AppVersion;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use TypeError;

class BigDecimalCastTest extends TestCase
{
    private BigDecimalCast $cast;

    private AppVersion $model;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cast = new BigDecimalCast;
        $this->model = new AppVersion;
    }

    #[Test]
    public function test_get_casts_database_string_to_big_decimal(): void
    {
        $amount = $this->cast->get($this->model, 'amount', '123.45', []);

        $this->assertInstanceOf(BigDecimal::class, $amount);
        $this->assertSame('123.45', $amount->__toString());
    }

    #[Test]
    public function test_get_preserves_trailing_zero_scale_from_database(): void
    {
        $amount = $this->cast->get($this->model, 'amount', '10.00', []);

        $this->assertSame('10.00', $amount->__toString());
    }

    #[Test]
    public function test_get_returns_null_for_null_value(): void
    {
        $this->assertNull($this->cast->get($this->model, 'amount', null, []));
    }

    #[Test]
    public function test_get_returns_null_for_unparsable_value(): void
    {
        $this->assertNull($this->cast->get($this->model, 'amount', 'not-a-number', []));
    }

    #[Test]
    public function test_set_converts_big_decimal_to_string_for_storage(): void
    {
        $amount = $this->cast->set($this->model, 'amount', BigDecimal::of('99.99'), []);

        $this->assertSame('99.99', $amount);
    }

    #[Test]
    public function test_set_preserves_precision_beyond_float_range(): void
    {
        $amount = $this->cast->set($this->model, 'amount', '12345678901234567890.123456789', []);

        $this->assertSame('12345678901234567890.123456789', $amount);
    }

    #[Test]
    public function test_set_returns_null_for_null_value(): void
    {
        $this->assertNull($this->cast->set($this->model, 'amount', null, []));
    }

    #[Test]
    public function setting_an_unparsable_value_fails_instead_of_storing_null(): void
    {
        $this->expectException(NumberFormatException::class);

        $this->cast->set($this->model, 'amount', 'not-a-number', []);
    }

    #[Test]
    public function setting_a_float_fails_because_it_has_already_lost_precision(): void
    {
        $this->expectException(TypeError::class);

        $this->cast->set($this->model, 'amount', 0.1, []);
    }
}
