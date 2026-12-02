<?php

namespace App\Modules\Storage\Images\Drivers;

use App\Modules\Storage\Images\ImageTransformOptions;
use GdImage;
use RuntimeException;

class GdImageDriver implements ImageDriverInterface
{
    public function name(): string
    {
        return 'gd';
    }

    public function isAvailable(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatefromstring');
    }

    public function supportsWebp(): bool
    {
        if (! $this->isAvailable() || ! function_exists('imagewebp')) {
            return false;
        }

        $info = gd_info();

        return (bool) ($info['WebP Support'] ?? false);
    }

    /**
     * {@inheritdoc}
     */
    public function transform(
        string $sourceBytes,
        ImageTransformOptions $options,
        string $targetFormat,
        int $maxDimension,
        int $maxSourcePixels,
    ): array {
        if (! $this->isAvailable()) {
            throw new RuntimeException('Extension PHP GD non disponible.');
        }

        $sizeInfo = @getimagesizefromstring($sourceBytes);
        if (! is_array($sizeInfo) || $sizeInfo[0] <= 0 || $sizeInfo[1] <= 0) {
            throw new RuntimeException('Image source invalide ou illisible.');
        }

        $srcW = (int) $sizeInfo[0];
        $srcH = (int) $sizeInfo[1];

        if (($srcW * $srcH) > $maxSourcePixels) {
            throw new RuntimeException('Image source trop grande en pixels (limite anti-surcharge atteinte).');
        }

        $srcImage = @imagecreatefromstring($sourceBytes);
        if (! $srcImage instanceof GdImage) {
            throw new RuntimeException('Impossible de décoder les pixels de l’image source avec GD.');
        }

        try {
            $geometry = self::computeGeometry($srcW, $srcH, $options, $maxDimension);
            $dstW = max(1, $geometry['dst_w']);
            $dstH = max(1, $geometry['dst_h']);

            $canvas = imagecreatetruecolor($dstW, $dstH);
            if (! $canvas instanceof GdImage) {
                throw new RuntimeException('Impossible d’allouer le canevas GD.');
            }

            try {
                $isAlphaFormat = in_array($targetFormat, [ImageTransformOptions::FORMAT_PNG, ImageTransformOptions::FORMAT_WEBP], true);

                if ($isAlphaFormat) {
                    imagealphablending($canvas, false);
                    imagesavealpha($canvas, true);
                    $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
                    if ($transparent !== false) {
                        imagefilledrectangle($canvas, 0, 0, $dstW, $dstH, $transparent);
                    }
                    imagealphablending($canvas, true);
                } else {
                    $white = imagecolorallocate($canvas, 255, 255, 255);
                    if ($white !== false) {
                        imagefilledrectangle($canvas, 0, 0, $dstW, $dstH, $white);
                    }
                }

                imagecopyresampled(
                    $canvas,
                    $srcImage,
                    $geometry['dst_x'],
                    $geometry['dst_y'],
                    $geometry['src_x'],
                    $geometry['src_y'],
                    $geometry['copy_w'],
                    $geometry['copy_h'],
                    $geometry['src_w'],
                    $geometry['src_h'],
                );

                if ($isAlphaFormat) {
                    imagesavealpha($canvas, true);
                }

                $encoded = $this->encode($canvas, $targetFormat, $options->quality);

                return [
                    'bytes' => $encoded['bytes'],
                    'mime_type' => $encoded['mime_type'],
                    'width' => $dstW,
                    'height' => $dstH,
                ];
            } finally {
                imagedestroy($canvas);
            }
        } finally {
            imagedestroy($srcImage);
        }
    }

    /**
     * Compute exact source crop and destination canvas geometry for `inside`, `cover`, `contain`, and `fill`.
     *
     * @return array{src_x: int, src_y: int, src_w: int, src_h: int, dst_x: int, dst_y: int, copy_w: int, copy_h: int, dst_w: int, dst_h: int}
     */
    public static function computeGeometry(
        int $srcW,
        int $srcH,
        ImageTransformOptions $options,
        int $maxDimension,
    ): array {
        $reqW = $options->effectiveWidth($maxDimension);
        $reqH = $options->effectiveHeight($maxDimension);

        if ($reqW === null && $reqH === null) {
            $scale = $options->scale ?? 1.0;
            $targetW = max(1, min($maxDimension, (int) round($srcW * $scale)));
            $targetH = max(1, min($maxDimension, (int) round($srcH * $scale)));

            if ($srcW > $maxDimension || $srcH > $maxDimension) {
                $ratio = min($maxDimension / $srcW, $maxDimension / $srcH);
                $targetW = max(1, (int) round($srcW * $ratio));
                $targetH = max(1, (int) round($srcH * $ratio));
            }

            return [
                'src_x' => 0,
                'src_y' => 0,
                'src_w' => $srcW,
                'src_h' => $srcH,
                'dst_x' => 0,
                'dst_y' => 0,
                'copy_w' => $targetW,
                'copy_h' => $targetH,
                'dst_w' => $targetW,
                'dst_h' => $targetH,
            ];
        }

        // Only one dimension provided -> proportional resize without upscaling
        if ($reqW !== null && $reqH === null) {
            $ratio = min(1.0, $reqW / $srcW);
            $targetW = max(1, (int) round($srcW * $ratio));
            $targetH = max(1, (int) round($srcH * $ratio));

            return [
                'src_x' => 0,
                'src_y' => 0,
                'src_w' => $srcW,
                'src_h' => $srcH,
                'dst_x' => 0,
                'dst_y' => 0,
                'copy_w' => $targetW,
                'copy_h' => $targetH,
                'dst_w' => $targetW,
                'dst_h' => $targetH,
            ];
        }

        if ($reqW === null) {
            $ratio = min(1.0, $reqH / $srcH);
            $targetW = max(1, (int) round($srcW * $ratio));
            $targetH = max(1, (int) round($srcH * $ratio));

            return [
                'src_x' => 0,
                'src_y' => 0,
                'src_w' => $srcW,
                'src_h' => $srcH,
                'dst_x' => 0,
                'dst_y' => 0,
                'copy_w' => $targetW,
                'copy_h' => $targetH,
                'dst_w' => $targetW,
                'dst_h' => $targetH,
            ];
        }

        // Both width & height provided
        $targetW = (int) $reqW;
        $targetH = (int) $reqH;

        if ($options->fit === ImageTransformOptions::FIT_COVER) {
            $srcRatio = $srcW / $srcH;
            $dstRatio = $targetW / $targetH;

            if ($srcRatio > $dstRatio) {
                $cropH = $srcH;
                $cropW = max(1, (int) round($srcH * $dstRatio));
                $srcX = max(0, (int) floor(($srcW - $cropW) / 2));
                $srcY = 0;
            } else {
                $cropW = $srcW;
                $cropH = max(1, (int) round($srcW / $dstRatio));
                $srcX = 0;
                $srcY = max(0, (int) floor(($srcH - $cropH) / 2));
            }

            return [
                'src_x' => $srcX,
                'src_y' => $srcY,
                'src_w' => $cropW,
                'src_h' => $cropH,
                'dst_x' => 0,
                'dst_y' => 0,
                'copy_w' => $targetW,
                'copy_h' => $targetH,
                'dst_w' => $targetW,
                'dst_h' => $targetH,
            ];
        }

        if ($options->fit === ImageTransformOptions::FIT_FILL) {
            return [
                'src_x' => 0,
                'src_y' => 0,
                'src_w' => $srcW,
                'src_h' => $srcH,
                'dst_x' => 0,
                'dst_y' => 0,
                'copy_w' => $targetW,
                'copy_h' => $targetH,
                'dst_w' => $targetW,
                'dst_h' => $targetH,
            ];
        }

        if ($options->fit === ImageTransformOptions::FIT_CONTAIN) {
            $ratio = min($targetW / $srcW, $targetH / $srcH);
            $copyW = max(1, (int) round($srcW * $ratio));
            $copyH = max(1, (int) round($srcH * $ratio));

            return [
                'src_x' => 0,
                'src_y' => 0,
                'src_w' => $srcW,
                'src_h' => $srcH,
                'dst_x' => max(0, (int) floor(($targetW - $copyW) / 2)),
                'dst_y' => max(0, (int) floor(($targetH - $copyH) / 2)),
                'copy_w' => $copyW,
                'copy_h' => $copyH,
                'dst_w' => $targetW,
                'dst_h' => $targetH,
            ];
        }

        // Default `inside`: preserve aspect ratio within targetW x targetH without upscaling
        $ratio = min(1.0, $targetW / $srcW, $targetH / $srcH);
        $outW = max(1, (int) round($srcW * $ratio));
        $outH = max(1, (int) round($srcH * $ratio));

        return [
            'src_x' => 0,
            'src_y' => 0,
            'src_w' => $srcW,
            'src_h' => $srcH,
            'dst_x' => 0,
            'dst_y' => 0,
            'copy_w' => $outW,
            'copy_h' => $outH,
            'dst_w' => $outW,
            'dst_h' => $outH,
        ];
    }

    /**
     * Encode a GdImage canvas to WebP, PNG, or JPEG bytes.
     *
     * @return array{bytes: string, mime_type: string}
     */
    private function encode(GdImage $canvas, string $targetFormat, int $quality): array
    {
        ob_start();

        try {
            if ($targetFormat === ImageTransformOptions::FORMAT_WEBP && $this->supportsWebp()) {
                $ok = imagewebp($canvas, null, $quality);
                $mime = 'image/webp';
            } elseif ($targetFormat === ImageTransformOptions::FORMAT_PNG) {
                $compressionLevel = (int) round((100 - $quality) * 9 / 100);
                $ok = imagepng($canvas, null, max(0, min(9, $compressionLevel)));
                $mime = 'image/png';
            } else {
                imageinterlace($canvas, true);
                $ok = imagejpeg($canvas, null, $quality);
                $mime = 'image/jpeg';
            }

            $bytes = ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();

            throw $e;
        }

        if (! $ok || ! is_string($bytes) || $bytes === '') {
            throw new RuntimeException('Échec de l’encodage de l’image avec GD.');
        }

        return [
            'bytes' => $bytes,
            'mime_type' => $mime,
        ];
    }
}
