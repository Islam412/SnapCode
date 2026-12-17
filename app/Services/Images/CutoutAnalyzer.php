<?php

namespace App\Services\Images;

class CutoutAnalyzer
{
    private const OPAQUE_ALPHA_MAX = 32;
    private const NEAR_WHITE_MIN = 235;
    private const MAX_SAMPLES_PER_AXIS = 200;

    /**
     * Analyze a transparent cut-out to flag likely bad results: empty output,
     * background not removed, or white products that blend into the background.
     *
     * @return array{coverage: float, white_ratio: float, opacity_mean: float, flags: array<int, string>}
     */
    public function analyze(\GdImage $image): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $stepX = max(1, (int) ceil($width / self::MAX_SAMPLES_PER_AXIS));
        $stepY = max(1, (int) ceil($height / self::MAX_SAMPLES_PER_AXIS));

        $sampled = 0;
        $opaque = 0;
        $nearWhite = 0;
        $alphaSum = 0.0;
        $isTrueColor = imageistruecolor($image);

        for ($y = 0; $y < $height; $y += $stepY) {
            for ($x = 0; $x < $width; $x += $stepX) {
                $color = imagecolorat($image, $x, $y);

                if ($isTrueColor) {
                    $alpha = ($color >> 24) & 0x7F;
                    $r = ($color >> 16) & 0xFF;
                    $g = ($color >> 8) & 0xFF;
                    $b = $color & 0xFF;
                } else {
                    $rgba = imagecolorsforindex($image, $color);
                    $alpha = (int) $rgba['alpha'];
                    $r = (int) $rgba['red'];
                    $g = (int) $rgba['green'];
                    $b = (int) $rgba['blue'];
                }

                $sampled++;
                $alphaSum += (127 - $alpha) / 127;

                if ($alpha <= self::OPAQUE_ALPHA_MAX) {
                    $opaque++;
                    if ($r >= self::NEAR_WHITE_MIN && $g >= self::NEAR_WHITE_MIN && $b >= self::NEAR_WHITE_MIN) {
                        $nearWhite++;
                    }
                }
            }
        }

        $coverage = $sampled > 0 ? $opaque / $sampled : 0.0;
        $whiteRatio = $opaque > 0 ? $nearWhite / $opaque : 0.0;
        $opacityMean = $sampled > 0 ? $alphaSum / $sampled : 0.0;

        $flags = [];
        if ($coverage < 0.02) {
            $flags[] = 'cutout_empty';
        } elseif ($coverage > 0.98) {
            $flags[] = 'cutout_bg_not_removed';
        }

        if ($coverage >= 0.02 && $whiteRatio > 0.80) {
            $flags[] = 'possible_white_product';
        }

        return [
            'coverage' => $coverage,
            'white_ratio' => $whiteRatio,
            'opacity_mean' => $opacityMean,
            'flags' => $flags,
        ];
    }
}
