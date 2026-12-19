<?php

declare(strict_types=1);

namespace App\Casts;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class BigDecimalCast implements CastsAttributes
{
    /**
     * Cast the given value.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?BigDecimal
    {
        try {
            if (is_null($value)) {
                return null;
            }

            return BigDecimal::of($value);
        } catch (MathException $e) {
            Log::warning('BigDecimalCast:get', [
                'value' => $value,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return null;
        }
    }

    /**
     * Prepare the given value for storage.
     *
     * A value that is not a number is refused, never stored as NULL: on a money column a silent NULL
     * is lost data. Input reaches here already validated, so this only fires on a programming error.
     * A float is refused too (strict types): it has already lost precision.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws MathException
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if (is_null($value)) {
            return null;
        }

        return BigDecimal::of($value)->__toString();
    }
}
