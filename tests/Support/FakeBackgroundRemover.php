<?php

namespace Tests\Support;

use App\Exceptions\BackgroundRemovalException;
use App\Services\Images\Contracts\BackgroundRemover;

class FakeBackgroundRemover implements BackgroundRemover
{
    /** @var array<int, string> */
    public array $failModels = [];

    /** cutout | opaque | white | empty */
    public string $mode = 'cutout';

    /** @var array<int, string> */
    public array $modeSequence = [];

    /** @var array<int, array{model: string, input: string, output: string}> */
    public array $calls = [];

    private int $callIndex = 0;

    public function remove(string $inputPath, string $outputPath, string $model): void
    {
        $this->calls[] = ['model' => $model, 'input' => $inputPath, 'output' => $outputPath];

        if (in_array($model, $this->failModels, true)) {
            throw new BackgroundRemovalException('Fake rembg failure for model '.$model, $model);
        }

        $mode = $this->modeSequence[$this->callIndex] ?? $this->mode;
        $this->callIndex++;

        $source = @imagecreatefromstring((string) file_get_contents($inputPath));

        if ($source === false) {
            throw new BackgroundRemovalException('Fake remover could not read input.', $model);
        }

        $width = imagesx($source);
        $height = imagesy($source);

        $output = imagecreatetruecolor($width, $height);
        imagealphablending($output, false);
        imagesavealpha($output, true);
        $transparent = imagecolorallocatealpha($output, 0, 0, 0, 127);
        imagefilledrectangle($output, 0, 0, $width - 1, $height - 1, $transparent);

        if ($mode === 'opaque') {
            imagealphablending($output, true);
            imagecopyresampled($output, $source, 0, 0, 0, 0, $width, $height, $width, $height);
        } elseif ($mode === 'white') {
            imagealphablending($output, true);
            $white = imagecolorallocate($output, 255, 255, 255);
            $boxW = (int) round($width * 0.6);
            $boxH = (int) round($height * 0.6);
            $x = (int) round(($width - $boxW) / 2);
            $y = (int) round(($height - $boxH) / 2);
            imagefilledrectangle($output, $x, $y, $x + $boxW - 1, $y + $boxH - 1, $white);
        } elseif ($mode === 'empty') {
            // Leave fully transparent.
        } else {
            // Default cutout: copy the source at 80% size in the center with a transparent border.
            imagealphablending($output, true);
            $innerW = (int) round($width * 0.8);
            $innerH = (int) round($height * 0.8);
            $dstX = (int) round(($width - $innerW) / 2);
            $dstY = (int) round(($height - $innerH) / 2);
            imagecopyresampled($output, $source, $dstX, $dstY, 0, 0, $innerW, $innerH, $width, $height);
        }

        imagepng($output, $outputPath);
        imagedestroy($output);
        imagedestroy($source);
    }
}
