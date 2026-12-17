<?php

namespace Tests\Unit;

use App\Services\Images\CutoutAnalyzer;
use App\Services\Images\WhiteBackgroundComposer;
use PHPUnit\Framework\TestCase;

class ImageToolsTest extends TestCase
{
    private function transparentCanvas(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $transparent);

        return $image;
    }

    public function test_composer_trims_scales_to_padding_and_composites_on_pure_white(): void
    {
        $cutout = $this->transparentCanvas(1600, 1600);
        imagealphablending($cutout, true);
        $red = imagecolorallocate($cutout, 200, 30, 30);
        // Product occupies 1500x1500 in the middle (50px transparent border).
        imagefilledrectangle($cutout, 50, 50, 1549, 1549, $red);

        $composer = new WhiteBackgroundComposer;
        $result = $composer->compose($cutout, 1200, 8, 92);
        imagedestroy($cutout);

        $this->assertSame(1200, $result['width']);
        $this->assertSame(1200, $result['height']);
        $this->assertSame(1500, $result['content_width']);
        $this->assertSame(1500, $result['content_height']);
        $this->assertEqualsWithDelta(1008 / 1500, $result['scale'], 0.001);

        $image = imagecreatefromstring($result['jpeg']);
        $this->assertNotFalse($image);

        // Corners must be pure white.
        foreach ([[0, 0], [1199, 0], [0, 1199], [1199, 1199]] as [$x, $y]) {
            $this->assertSame(0xFFFFFF, imagecolorat($image, $x, $y) & 0xFFFFFF);
        }

        // Padding is 8% of 1200 = 96px on each side; the content spans 96..1103.
        $this->assertSame(0xFFFFFF, imagecolorat($image, 94, 600) & 0xFFFFFF);
        $centerColor = imagecolorat($image, 600, 600);
        $this->assertGreaterThan(150, ($centerColor >> 16) & 0xFF);
        $this->assertLessThan(80, ($centerColor >> 8) & 0xFF);

        imagedestroy($image);
    }

    public function test_composer_never_upscales_and_keeps_source_size_for_small_images(): void
    {
        $cutout = $this->transparentCanvas(900, 900);
        imagealphablending($cutout, true);
        $blue = imagecolorallocate($cutout, 20, 40, 200);
        // 500x300 product placed off-center.
        imagefilledrectangle($cutout, 100, 50, 599, 349, $blue);

        $composer = new WhiteBackgroundComposer;
        $result = $composer->compose($cutout, 1200, 8, 92);
        imagedestroy($cutout);

        $this->assertSame(900, $result['width']);
        $this->assertSame(900, $result['height']);
        $this->assertSame(500, $result['content_width']);
        $this->assertSame(300, $result['content_height']);
        $this->assertSame(1.0, $result['scale']);

        $image = imagecreatefromstring($result['jpeg']);
        // Centered: x from 200..699, y from 300..599.
        $this->assertSame(0xFFFFFF, imagecolorat($image, 190, 450) & 0xFFFFFF);
        $this->assertGreaterThan(150, imagecolorat($image, 450, 450) & 0xFF);
        $this->assertSame(0xFFFFFF, imagecolorat($image, 710, 450) & 0xFFFFFF);
        imagedestroy($image);
    }

    public function test_composer_returns_white_canvas_for_empty_cutouts(): void
    {
        $cutout = $this->transparentCanvas(1000, 1000);

        $composer = new WhiteBackgroundComposer;
        $this->assertNull($composer->contentBox($cutout));

        $result = $composer->compose($cutout, 1200, 8, 92);
        imagedestroy($cutout);

        $image = imagecreatefromstring($result['jpeg']);
        foreach ([[0, 0], [500, 500], [999, 999]] as [$x, $y]) {
            $this->assertSame(0xFFFFFF, imagecolorat($image, $x, $y) & 0xFFFFFF);
        }
        imagedestroy($image);
    }

    public function test_cutout_analyzer_flags_bad_cutouts(): void
    {
        $analyzer = new CutoutAnalyzer;

        // Good cutout: a centered opaque product on a transparent background.
        $good = $this->transparentCanvas(400, 400);
        imagealphablending($good, true);
        $dark = imagecolorallocate($good, 40, 60, 90);
        imagefilledrectangle($good, 100, 80, 299, 319, $dark);
        $goodResult = $analyzer->analyze($good);
        imagedestroy($good);
        $this->assertSame([], $goodResult['flags']);
        $this->assertEqualsWithDelta(0.30, $goodResult['coverage'], 0.02);

        // Background not removed: fully opaque.
        $opaque = imagecreatetruecolor(400, 400);
        imagefilledrectangle($opaque, 0, 0, 399, 399, imagecolorallocate($opaque, 120, 120, 120));
        $opaqueResult = $analyzer->analyze($opaque);
        imagedestroy($opaque);
        $this->assertContains('cutout_bg_not_removed', $opaqueResult['flags']);

        // White product on transparent background.
        $white = $this->transparentCanvas(400, 400);
        imagealphablending($white, true);
        imagefilledrectangle($white, 100, 100, 299, 299, imagecolorallocate($white, 250, 250, 250));
        $whiteResult = $analyzer->analyze($white);
        imagedestroy($white);
        $this->assertContains('possible_white_product', $whiteResult['flags']);

        // Empty cutout.
        $empty = $this->transparentCanvas(400, 400);
        $emptyResult = $analyzer->analyze($empty);
        imagedestroy($empty);
        $this->assertContains('cutout_empty', $emptyResult['flags']);
    }
}
