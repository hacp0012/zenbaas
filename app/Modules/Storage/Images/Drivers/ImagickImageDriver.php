<?php

namespace App\Modules\Storage\Images\Drivers;

use App\Modules\Storage\Images\ImageTransformOptions;
use RuntimeException;

class ImagickImageDriver implements ImageDriverInterface
{
    public function name(): string
    {
        return 'imagick';
    }

    public function isAvailable(): bool
    {
        return extension_loaded('imagick') && class_exists('Imagick');
    }

    public function supportsWebp(): bool
    {
        if (! $this->isAvailable()) {
            return false;
        }

        try {
            $class = 'Imagick';
            /** @var callable $queryFormats */
            $queryFormats = [$class, 'queryFormats'];
            $formats = $queryFormats('WEBP');

            return is_array($formats) && count($formats) > 0;
        } catch (\Throwable) {
            return false;
        }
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
            throw new RuntimeException('Extension PHP Imagick non disponible.');
        }

        $class = 'Imagick';
        $imagick = new $class;

        try {
            $this->call($imagick, 'readImageBlob', [$sourceBytes]);
            $this->call($imagick, 'autoOrient');

            $srcW = (int) $this->call($imagick, 'getImageWidth');
            $srcH = (int) $this->call($imagick, 'getImageHeight');

            if ($srcW <= 0 || $srcH <= 0) {
                throw new RuntimeException('Dimensions de l’image source invalides.');
            }

            if (($srcW * $srcH) > $maxSourcePixels) {
                throw new RuntimeException('Image source trop grande en pixels (limite anti-surcharge atteinte).');
            }

            $geometry = GdImageDriver::computeGeometry($srcW, $srcH, $options, $maxDimension);

            if ($geometry['src_x'] > 0 || $geometry['src_y'] > 0 || $geometry['src_w'] !== $srcW || $geometry['src_h'] !== $srcH) {
                $this->call($imagick, 'cropImage', [
                    $geometry['src_w'],
                    $geometry['src_h'],
                    $geometry['src_x'],
                    $geometry['src_y'],
                ]);
                $this->call($imagick, 'setImagePage', [0, 0, 0, 0]);
            }

            if ($geometry['copy_w'] !== $geometry['src_w'] || $geometry['copy_h'] !== $geometry['src_h']) {
                $this->call($imagick, 'thumbnailImage', [
                    $geometry['copy_w'],
                    $geometry['copy_h'],
                    false,
                ]);
            }

            if ($geometry['dst_w'] !== $geometry['copy_w'] || $geometry['dst_h'] !== $geometry['copy_h']) {
                $bgColor = in_array($targetFormat, [ImageTransformOptions::FORMAT_PNG, ImageTransformOptions::FORMAT_WEBP], true)
                    ? 'none'
                    : 'white';
                $this->call($imagick, 'setImageBackgroundColor', [$bgColor]);
                $this->call($imagick, 'extentImage', [
                    $geometry['dst_w'],
                    $geometry['dst_h'],
                    -$geometry['dst_x'],
                    -$geometry['dst_y'],
                ]);
            }

            $this->call($imagick, 'stripImage');

            if ($targetFormat === ImageTransformOptions::FORMAT_WEBP && $this->supportsWebp()) {
                $this->call($imagick, 'setImageFormat', ['webp']);
                $this->call($imagick, 'setImageCompressionQuality', [$options->quality]);
                $mime = 'image/webp';
            } elseif ($targetFormat === ImageTransformOptions::FORMAT_PNG) {
                $this->call($imagick, 'setImageFormat', ['png']);
                $this->call($imagick, 'setImageCompressionQuality', [$options->quality]);
                $mime = 'image/png';
            } else {
                $this->call($imagick, 'setImageBackgroundColor', ['white']);
                $this->call($imagick, 'setImageFormat', ['jpeg']);
                $this->call($imagick, 'setImageCompressionQuality', [$options->quality]);
                $mime = 'image/jpeg';
            }

            $bytes = (string) $this->call($imagick, 'getImageBlob');
            $finalW = (int) $this->call($imagick, 'getImageWidth');
            $finalH = (int) $this->call($imagick, 'getImageHeight');

            if ($bytes === '') {
                throw new RuntimeException('Échec de l’encodage de l’image avec Imagick.');
            }

            return [
                'bytes' => $bytes,
                'mime_type' => $mime,
                'width' => $finalW,
                'height' => $finalH,
            ];
        } finally {
            $this->call($imagick, 'clear');
            $this->call($imagick, 'destroy');
        }
    }

    /**
     * Invoke a method on an Imagick instance without requiring PECL stubs at static analysis time.
     *
     * @param  array<int, mixed>  $arguments
     */
    private function call(object $instance, string $method, array $arguments = []): mixed
    {
        /** @var callable $callable */
        $callable = [$instance, $method];

        return $callable(...$arguments);
    }
}
