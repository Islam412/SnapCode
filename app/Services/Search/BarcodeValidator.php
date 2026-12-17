<?php

namespace App\Services\Search;

class BarcodeValidator
{
    public const SUPPORTED_LENGTHS = [8, 12, 13, 14];

    /**
     * Strip spaces and dashes; return digits only, or null when empty.
     */
    public function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/[\s\-]+/', '', trim($value)) ?? '';

        if ($digits === '') {
            return null;
        }

        return preg_replace('/\D+/', '', $digits) ?: null;
    }

    public function isValid(?string $barcode): bool
    {
        if ($barcode === null) {
            return false;
        }

        if (! preg_match('/^\d+$/', $barcode)) {
            return false;
        }

        $length = strlen($barcode);

        if (! in_array($length, self::SUPPORTED_LENGTHS, true)) {
            return false;
        }

        $expected = $this->checkDigit(substr($barcode, 0, -1));

        return $expected === (int) $barcode[$length - 1];
    }

    /**
     * GS1 mod-10 check digit for the payload (all digits except the check digit).
     */
    public function checkDigit(string $payload): int
    {
        $sum = 0;
        $weight = 3;

        for ($i = strlen($payload) - 1; $i >= 0; $i--) {
            $sum += ((int) $payload[$i]) * $weight;
            $weight = $weight === 3 ? 1 : 3;
        }

        return (10 - ($sum % 10)) % 10;
    }

    /**
     * Canonical GTIN-14 form (left-padded with zeros) so that UPC-A, EAN-13
     * and GTIN-14 representations of the same item compare equal.
     */
    public function canonical(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $code) ?? '';

        if ($digits === '' || strlen($digits) > 14) {
            return null;
        }

        return str_pad($digits, 14, '0', STR_PAD_LEFT);
    }

    public function matches(?string $requestedBarcode, ?string $providerCode): bool
    {
        $left = $this->canonical($requestedBarcode);
        $right = $this->canonical($providerCode);

        return $left !== null && $right !== null && $left === $right;
    }
}
