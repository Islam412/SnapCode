<?php

namespace Tests\Unit;

use App\Services\Images\PerceptualHash;
use PHPUnit\Framework\TestCase;
use Tests\Support\ImageFixtures;

class PerceptualHashTest extends TestCase
{
    public function test_identical_images_have_zero_distance_and_different_images_differ(): void
    {
        $hash = new PerceptualHash;

        $bytes = ImageFixtures::jpeg(900, 900, 1);
        $a = $hash->hashFromBytes($bytes);
        $b = $hash->hashFromBytes($bytes);

        $this->assertNotNull($a);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $a);
        $this->assertSame(0, $hash->distance($a, $b));

        $other = $hash->hashFromBytes(ImageFixtures::jpeg(900, 900, 2));
        $this->assertNotNull($other);
        $this->assertGreaterThan(0, $hash->distance($a, $other));

        $this->assertNull($hash->hashFromBytes('not-an-image'));
    }

    public function test_resized_version_of_the_same_image_stays_close(): void
    {
        $hash = new PerceptualHash;

        $original = imagecreatefromstring(ImageFixtures::jpeg(1000, 1000, 7));
        $resized = imagecreatetruecolor(800, 800);
        imagecopyresampled($resized, $original, 0, 0, 0, 0, 800, 800, 1000, 1000);

        ob_start();
        imagejpeg($resized, null, 88);
        $resizedBytes = (string) ob_get_clean();

        imagedestroy($resized);
        imagedestroy($original);

        $a = $hash->hashFromBytes(ImageFixtures::jpeg(1000, 1000, 7));
        $b = $hash->hashFromBytes($resizedBytes);

        $this->assertNotNull($a);
        $this->assertNotNull($b);
        $this->assertLessThanOrEqual(8, $hash->distance($a, $b));
    }
}
