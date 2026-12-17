<?php

namespace Tests\Support;

class ImageFixtures
{
    /**
     * Build a deterministic patterned JPEG with distinct visual structure per seed.
     */
    public static function jpeg(int $width, int $height, int $seed = 1, int $quality = 90): string
    {
        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 170, 180, 195);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $background);

        // Deterministic pseudo-random blocks (LCG so it is stable across PHP versions).
        $state = ($seed * 7919 + 104729) & 0x7FFFFFFF;
        $next = function () use (&$state): int {
            $state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;

            return $state;
        };

        $blocks = 14;
        for ($i = 0; $i < $blocks; $i++) {
            $bw = (int) round($width * (0.12 + ($next() % 22) / 100));
            $bh = (int) round($height * (0.12 + ($next() % 22) / 100));
            $x = $next() % max(1, $width - $bw);
            $y = $next() % max(1, $height - $bh);
            $r = 20 + ($next() % 140);
            $g = 20 + ($next() % 140);
            $b = 20 + ($next() % 140);
            $color = imagecolorallocate($image, $r, $g, $b);
            imagefilledrectangle($image, $x, $y, $x + $bw, $y + $bh, $color);
        }

        ob_start();
        imagejpeg($image, null, $quality);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    public static function corrupt(): string
    {
        return "this is definitely not a valid image file\n";
    }
}
