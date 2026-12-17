<?php

namespace App\Services\Images;

class PerceptualHash
{
    /** @var array<int, array<int, float>> cos table [frequency][pixel] */
    private array $cos = [];

    public function __construct()
    {
        for ($u = 0; $u < 8; $u++) {
            for ($x = 0; $x < 32; $x++) {
                $this->cos[$u][$x] = cos((2 * $x + 1) * $u * M_PI / 64);
            }
        }
    }

    public function hashFromBytes(string $bytes): ?string
    {
        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            return null;
        }

        $hash = $this->hashFromImage($image);
        imagedestroy($image);

        return $hash;
    }

    /**
     * Compute a 64-bit DCT perceptual hash as 16 hex characters.
     */
    public function hashFromImage(\GdImage $image): string
    {
        $width = imagesx($image);
        $height = imagesy($image);

        $small = imagecreatetruecolor(32, 32);
        $white = imagecolorallocate($small, 255, 255, 255);
        imagefilledrectangle($small, 0, 0, 31, 31, $white);
        imagealphablending($small, true);
        imagecopyresampled($small, $image, 0, 0, 0, 0, 32, 32, $width, $height);

        $gray = [];
        for ($y = 0; $y < 32; $y++) {
            for ($x = 0; $x < 32; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $gray[$y][$x] = 0.299 * $r + 0.587 * $g + 0.114 * $b;
            }
        }
        imagedestroy($small);

        $coeffs = [];
        for ($u = 0; $u < 8; $u++) {
            for ($v = 0; $v < 8; $v++) {
                $sum = 0.0;
                for ($y = 0; $y < 32; $y++) {
                    $cy = $this->cos[$v][$y];
                    $row = $gray[$y];
                    for ($x = 0; $x < 32; $x++) {
                        $sum += $row[$x] * $this->cos[$u][$x] * $cy;
                    }
                }
                $cu = $u === 0 ? 1 / sqrt(2) : 1.0;
                $cv = $v === 0 ? 1 / sqrt(2) : 1.0;
                $coeffs[$u * 8 + $v] = $sum * 0.25 * $cu * $cv;
            }
        }

        // Median of the 63 AC coefficients.
        $ac = array_values(array_slice($coeffs, 1));
        sort($ac);
        $median = $ac[intdiv(count($ac), 2)];

        $bits = '';
        foreach ($coeffs as $index => $coefficient) {
            $bits .= $index === 0 ? '1' : ($coefficient >= $median ? '1' : '0');
        }

        $hex = '';
        for ($i = 0; $i < 64; $i += 4) {
            $hex .= dechex(bindec(substr($bits, $i, 4)));
        }

        return $hex;
    }

    /**
     * Hamming distance between two hex hashes (0 = identical).
     */
    public function distance(string $a, string $b): int
    {
        if (strlen($a) !== strlen($b) || $a === '' || strlen($a) % 2 !== 0) {
            return PHP_INT_MAX;
        }

        $binA = @hex2bin($a);
        $binB = @hex2bin($b);

        if ($binA === false || $binB === false) {
            return PHP_INT_MAX;
        }

        $xor = $binA ^ $binB;
        $count = 0;
        $length = strlen($xor);

        for ($i = 0; $i < $length; $i++) {
            $count += substr_count(decbin(ord($xor[$i])), '1');
        }

        return $count;
    }
}
