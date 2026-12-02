<?php

namespace App\Modules\Storage\Images\Drivers;

use App\Modules\Storage\Images\ImageTransformOptions;

interface ImageDriverInterface
{
    /**
     * Short driver identifier (e.g. `imagick`, `gd`, `fake`).
     */
    public function name(): string;

    /**
     * Whether this driver is available in the current PHP runtime.
     */
    public function isAvailable(): bool;

    /**
     * Whether this driver can encode WebP output.
     */
    public function supportsWebp(): bool;

    /**
     * Transform raw image binary bytes according to validated options and target format (`webp`|`jpeg`|`png`).
     *
     * @return array{bytes: string, mime_type: string, width: int, height: int}
     */
    public function transform(
        string $sourceBytes,
        ImageTransformOptions $options,
        string $targetFormat,
        int $maxDimension,
        int $maxSourcePixels,
    ): array;
}
