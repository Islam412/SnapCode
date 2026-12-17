<?php

namespace App\Services\Images;

class DownloadedImage
{
    public function __construct(
        public readonly string $bytes,
        public readonly ?string $contentType,
        public readonly string $finalUrl,
    ) {}
}
