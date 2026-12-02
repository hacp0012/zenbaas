<?php

namespace App\Modules\Storage\Images;

use Illuminate\Http\Request;

class ImageTransformOptions
{
    public const FIT_INSIDE = 'inside';

    public const FIT_COVER = 'cover';

    public const FIT_CONTAIN = 'contain';

    public const FIT_FILL = 'fill';

    /** @var array<int, string> */
    public const VALID_FITS = [
        self::FIT_INSIDE,
        self::FIT_COVER,
        self::FIT_CONTAIN,
        self::FIT_FILL,
    ];

    public const FORMAT_AUTO = 'auto';

    public const FORMAT_WEBP = 'webp';

    public const FORMAT_JPEG = 'jpeg';

    public const FORMAT_PNG = 'png';

    public const FORMAT_ORIGINAL = 'original';

    /** @var array<int, string> */
    public const VALID_FORMATS = [
        self::FORMAT_AUTO,
        self::FORMAT_WEBP,
        self::FORMAT_JPEG,
        self::FORMAT_PNG,
        self::FORMAT_ORIGINAL,
    ];

    /** @var array<int, string> */
    public const QUERY_KEYS = [
        'w',
        'width',
        'h',
        'height',
        'scale',
        'dpr',
        'fit',
        'q',
        'quality',
        'format',
    ];

    public function __construct(
        public readonly ?int $width = null,
        public readonly ?int $height = null,
        public readonly ?float $scale = null,
        public readonly float $dpr = 1.0,
        public readonly string $fit = self::FIT_INSIDE,
        public readonly int $quality = 80,
        public readonly string $format = self::FORMAT_ORIGINAL,
    ) {}

    /**
     * Determine whether an incoming HTTP request carries any image transformation parameters.
     */
    public static function hasTransformQuery(Request $request): bool
    {
        foreach (self::QUERY_KEYS as $key) {
            $value = $request->query($key);
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Build validated, clamped options from an HTTP request query string.
     */
    public static function fromRequest(
        Request $request,
        int $maxDimension = 2048,
        int $defaultQuality = 80,
        string $defaultFormat = self::FORMAT_ORIGINAL,
    ): self {
        return self::fromArray([
            'width' => $request->query('w', $request->query('width')),
            'height' => $request->query('h', $request->query('height')),
            'scale' => $request->query('scale'),
            'dpr' => $request->query('dpr'),
            'fit' => $request->query('fit'),
            'quality' => $request->query('q', $request->query('quality')),
            'format' => $request->query('format'),
        ], $maxDimension, $defaultQuality, $defaultFormat);
    }

    /**
     * Build validated, clamped options from an arbitrary input array (API, upload, MCP, or Web Function).
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromArray(
        array $input,
        int $maxDimension = 2048,
        int $defaultQuality = 80,
        string $defaultFormat = self::FORMAT_ORIGINAL,
    ): self {
        $safeMaxDim = max(64, min(4096, $maxDimension));

        $rawWidth = $input['width'] ?? $input['w'] ?? $input['max_width'] ?? null;
        $rawHeight = $input['height'] ?? $input['h'] ?? $input['max_height'] ?? null;
        $rawScale = $input['scale'] ?? null;
        $rawDpr = $input['dpr'] ?? 1.0;
        $rawFit = strtolower(trim((string) ($input['fit'] ?? self::FIT_INSIDE)));
        $rawQuality = $input['quality'] ?? $input['q'] ?? $defaultQuality;
        $rawFormat = strtolower(trim((string) ($input['format'] ?? $defaultFormat)));

        $width = is_numeric($rawWidth) && (int) $rawWidth > 0
            ? max(16, min($safeMaxDim, (int) round((float) $rawWidth)))
            : null;

        $height = is_numeric($rawHeight) && (int) $rawHeight > 0
            ? max(16, min($safeMaxDim, (int) round((float) $rawHeight)))
            : null;

        $scale = is_numeric($rawScale) && (float) $rawScale > 0
            ? round(max(0.1, min(1.0, (float) $rawScale)), 2)
            : null;

        $dpr = is_numeric($rawDpr) && (float) $rawDpr > 0
            ? round(max(1.0, min(3.0, (float) $rawDpr)), 2)
            : 1.0;

        if ($rawFit === 'scale') {
            $rawFit = self::FIT_INSIDE;
        }
        $fit = in_array($rawFit, self::VALID_FITS, true) ? $rawFit : self::FIT_INSIDE;

        $quality = is_numeric($rawQuality)
            ? max(10, min(95, (int) round((float) $rawQuality)))
            : max(10, min(95, $defaultQuality));

        if ($rawFormat === 'jpg') {
            $rawFormat = self::FORMAT_JPEG;
        }
        $format = in_array($rawFormat, self::VALID_FORMATS, true)
            ? $rawFormat
            : (in_array($defaultFormat, self::VALID_FORMATS, true) ? $defaultFormat : self::FORMAT_ORIGINAL);

        return new self(
            width: $width,
            height: $height,
            scale: $scale,
            dpr: $dpr,
            fit: $fit,
            quality: $quality,
            format: $format,
        );
    }

    /**
     * Resolve effective target pixel width after applying DPR and upper dimension cap.
     */
    public function effectiveWidth(int $maxDimension = 2048): ?int
    {
        if ($this->width === null) {
            return null;
        }

        return max(16, min($maxDimension, (int) round($this->width * $this->dpr)));
    }

    /**
     * Resolve effective target pixel height after applying DPR and upper dimension cap.
     */
    public function effectiveHeight(int $maxDimension = 2048): ?int
    {
        if ($this->height === null) {
            return null;
        }

        return max(16, min($maxDimension, (int) round($this->height * $this->dpr)));
    }

    /**
     * Compute a deterministic cache key for this option set and resolved output format.
     */
    public function cacheKey(string $resolvedFormat, int $maxDimension = 2048): string
    {
        $canonical = implode('|', [
            'w='.($this->effectiveWidth($maxDimension) ?? 'auto'),
            'h='.($this->effectiveHeight($maxDimension) ?? 'auto'),
            's='.($this->scale !== null ? number_format($this->scale, 2, '.', '') : '1.00'),
            'fit='.$this->fit,
            'q='.$this->quality,
            'fmt='.$resolvedFormat,
        ]);

        return substr(hash('sha256', $canonical), 0, 24);
    }

    /**
     * Export canonical query parameters for building URLs.
     *
     * @return array<string, string|int|float>
     */
    public function toQueryParams(): array
    {
        $params = [];

        if ($this->width !== null) {
            $params['w'] = $this->width;
        }

        if ($this->height !== null) {
            $params['h'] = $this->height;
        }

        if ($this->scale !== null && $this->scale < 1.0) {
            $params['scale'] = $this->scale;
        }

        if ($this->dpr > 1.0) {
            $params['dpr'] = $this->dpr;
        }

        if ($this->fit !== self::FIT_INSIDE) {
            $params['fit'] = $this->fit;
        }

        $params['q'] = $this->quality;

        if ($this->format !== self::FORMAT_ORIGINAL) {
            $params['format'] = $this->format;
        }

        return $params;
    }
}
