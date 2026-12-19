<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Requests\GenericRequest;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Money input reaches BigDecimal through BaseRequest::bigDecimal. Input that is not a number is refused
 * as a 422 on its field, never stored as NULL and never a 500.
 */
class BaseRequestBigDecimalTest extends TestCase
{
    #[Test]
    public function a_decimal_string_keeps_its_exact_value(): void
    {
        $amount = GenericRequest::create('/', 'POST', ['amount' => '1.50'])->bigDecimal('amount');

        self::assertInstanceOf(BigDecimal::class, $amount);
        self::assertSame('1.50', (string) $amount);
    }

    #[Test]
    public function a_json_number_is_accepted(): void
    {
        self::assertSame('1.5', (string) GenericRequest::create('/', 'POST', ['amount' => 1.5])->bigDecimal('amount'));
        self::assertSame('20', (string) GenericRequest::create('/', 'POST', ['amount' => 20])->bigDecimal('amount'));
    }

    #[Test]
    public function a_json_number_keeps_every_significant_digit(): void
    {
        $request = GenericRequest::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"amount": 1234567890123.45}');

        self::assertSame('1234567890123.45', (string) $request->bigDecimal('amount'));
    }

    #[Test]
    public function an_absent_or_empty_value_is_the_default(): void
    {
        $default = BigDecimal::of('0');

        self::assertSame($default, GenericRequest::create('/', 'POST')->bigDecimal('amount', $default));
        self::assertSame($default, GenericRequest::create('/', 'POST', ['amount' => ''])->bigDecimal('amount', $default));
        self::assertSame($default, GenericRequest::create('/', 'POST', ['amount' => null])->bigDecimal('amount', $default));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidAmounts(): array
    {
        return [
            'not a number' => ['abc'],
            'an array' => [['1']],
            'a boolean' => [true],
        ];
    }

    #[Test]
    #[DataProvider('invalidAmounts')]
    public function input_that_is_not_a_number_is_a_validation_error(mixed $amount): void
    {
        try {
            GenericRequest::create('/', 'POST', ['amount' => $amount])->bigDecimal('amount');
            self::fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            self::assertSame(['amount' => ['The amount field must be a number.']], $exception->errors());
        }
    }
}
