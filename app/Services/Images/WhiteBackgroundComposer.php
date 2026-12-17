<?php

namespace App\Services\Images;

class WhiteBackgroundComposer
{
    /** Alpha values at or above this are treated as invisible (GD: 0 opaque .. 127 transparent). */
    private const VISIBLE_ALPHA_MAX = 119;

    /**
     * Composite a transparent cut-out onto a pure white square canvas, centered
     * with padding, never upscaling. The transparent border is trimmed first so
     * the product itself receives the configured margin. Canvas side =
     * min($outputSize, source long side).
     *
     * @return array{jpeg: string, width: int, height: int, canvas_side: int, scale: float, content_width: int, content_height: int}
     */
    public function compose(\GdImage $cutout, int $outputSize, int $paddingPercent, int $jpgQuality): array
    {
        $sourceWidth = imagesx($cutout);
        $sourceHeight = imagesy($cutout);

        $side = max(1, min($outputSize, max($sourceWidth, $sourceHeight)));
        $padding = max(0, min(45, $paddingPercent));
        $inner = $side * (1 - 2 * $padding / 100);

        $box = $this->contentBox($cutout);

        if ($box === null) {
            // Empty / fully transparent cut-out: keep the source framing.
            $srcX = 0;
            $srcY = 0;
            $contentWidth = $sourceWidth;
            $contentHeight = $sourceHeight;
        } else {
            [$srcX, $srcY, $contentWidth, $contentHeight] = $box;
        }

        $scale = min($inner / $contentWidth, $inner / $contentHeight);
        // Never upscale.
        $scale = min(1.0, $scale);

        $newWidth = max(1, (int) round($contentWidth * $scale));
        $newHeight = max(1, (int) round($contentHeight * $scale));

        $canvas = imagecreatetruecolor($side, $side);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $side - 1, $side - 1, $white);
        imagealphablending($canvas, true);

        $resized = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
        imagefilledrectangle($resized, 0, 0, $newWidth - 1, $newHeight - 1, $transparent);
        imagecopyresampled($resized, $cutout, 0, 0, $srcX, $srcY, $newWidth, $newHeight, $contentWidth, $contentHeight);

        $dstX = (int) floor(($side - $newWidth) / 2);
        $dstY = (int) floor(($side - $newHeight) / 2);
        imagecopy($canvas, $resized, $dstX, $dstY, 0, 0, $newWidth, $newHeight);

        ob_start();
        imagejpeg($canvas, null, max(1, min(100, $jpgQuality)));
        $jpeg = (string) ob_get_clean();

        imagedestroy($resized);
        imagedestroy($canvas);

        return [
            'jpeg' => $jpeg,
            'width' => $side,
            'height' => $side,
            'canvas_side' => $side,
            'scale' => $scale,
            'content_width' => $contentWidth,
            'content_height' => $contentHeight,
        ];
    }

    /**
     * Bounding box of visible pixels as [x, y, width, height], or null when the
     * image is fully transparent.
     *
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    public function contentBox(\GdImage $image): ?array
    {
        $width = imagesx($image);
        $height = imagesy($image);

        $minX = $width;
        $minY = $height;
        $maxX = -1;
        $maxY = -1;

        if (imageistruecolor($image)) {
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $alpha = (imagecolorat($image, $x, $y) >> 24) & 0x7F;
                    if ($alpha <= self::VISIBLE_ALPHA_MAX) {
                        if ($x < $minX) {
                            $minX = $x;
                        }
                        if ($x > $maxX) {
                            $maxX = $x;
                        }
                        if ($y < $minY) {
                            $minY = $y;
                        }
                        $maxY = $y;
                    }
                }
            }
        } else {
            $transparentIndex = imagecolortransparent($image);
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $color = imagecolorat($image, $x, $y);
                    if ($color === $transparentIndex) {
                        continue;
                    }
                    $rgba = imagecolorsforindex($image, $color);
                    if (((int) $rgba['alpha']) <= self::VISIBLE_ALPHA_MAX) {
                        if ($x < $minX) {
                            $minX = $x;
                        }
                        if ($x > $maxX) {
                            $maxX = $x;
                        }
                        if ($y < $minY) {
                            $minY = $y;
                        }
                        $maxY = $y;
                    }
                }
            }
        }

        if ($maxX < $minX || $maxY < $minY) {
            return null;
        }

        return [$minX, $minY, $maxX - $minX + 1, $maxY - $minY + 1];
    }
}
