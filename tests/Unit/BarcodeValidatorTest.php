<?php

namespace Tests\Unit;

use App\Services\Search\BarcodeValidator;
use PHPUnit\Framework\TestCase;

class BarcodeValidatorTest extends TestCase
{
    private BarcodeValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new BarcodeValidator;
    }

    public function test_it_normalizes_digits_and_returns_null_for_empty_values(): void
    {
        $this->assertSame('3560070791460', $this->validator->normalize(' 3560-0707 91460 '));
        $this->assertNull($this->validator->normalize('   '));
        $this->assertNull($this->validator->normalize(null));
    }

    public function test_it_validates_supported_gtin_formats_and_check_digits(): void
    {
        // EAN-13, EAN-8, UPC-A, GTIN-14
        $this->assertTrue($this->validator->isValid('3560070791460'));
        $this->assertTrue($this->validator->isValid('96385074'));
        $this->assertTrue($this->validator->isValid('036000291452'));
        $this->assertTrue($this->validator->isValid('10036000291459'));

        // Wrong check digit.
        $this->assertFalse($this->validator->isValid('3560070791461'));
        // Unsupported length (5 digits).
        $this->assertFalse($this->validator->isValid('12345'));
        // Non-numeric input.
        $this->assertFalse($this->validator->isValid('35600707914A0'));
        $this->assertFalse($this->validator->isValid(null));
    }

    public function test_it_computes_gs1_check_digits(): void
    {
        $this->assertSame(7, $this->validator->checkDigit('590123412345'));
        $this->assertSame(0, $this->validator->checkDigit('356007079146'));
    }

    public function test_it_matches_equivalent_canonical_gtin_forms_only(): void
    {
        $this->assertTrue($this->validator->matches('036000291452', '00036000291452'));
        $this->assertTrue($this->validator->matches('3560070791460', '3560070791460'));
        $this->assertFalse($this->validator->matches('3560070791460', '3560070791461'));
        $this->assertFalse($this->validator->matches(null, '3560070791460'));
    }
}
