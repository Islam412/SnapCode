<?php

namespace App\Services\Images\Contracts;

use App\Exceptions\BackgroundRemovalException;

interface BackgroundRemover
{
    /**
     * Remove the background of $inputPath using $model and write a transparent
     * PNG to $outputPath.
     *
     * @throws BackgroundRemovalException
     */
    public function remove(string $inputPath, string $outputPath, string $model): void;
}
