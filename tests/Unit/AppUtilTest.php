<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\AppUtil;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Guards the one-time code generator: a code of the wrong length or with non-digits is unusable, and the
 * leading zeros are part of the code, not padding a client may strip.
 */
class AppUtilTest extends TestCase
{
    #[Test]
    public function a_one_time_code_is_all_digits_at_the_requested_length(): void
    {
        foreach ([4, 6, 8] as $length) {
            for ($attempt = 0; $attempt < 50; $attempt++) {
                self::assertMatchesRegularExpression('/^\d{'.$length.'}$/', AppUtil::generateOtp($length));
            }
        }
    }
}
