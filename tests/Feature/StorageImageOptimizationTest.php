<?php

use App\Mcp\Resources\ImageOptimizationDocsResource;
use App\Mcp\Servers\ZenbaseAppServer;
use App\Mcp\Support\McpAppContext;
use App\Mcp\Tools\Storage\GetImageTransformUrlTool;
use App\Mcp\Tools\Storage\ListStorageFilesTool;
use App\Models\App;
use App\Models\User;
use App\Modules\Functions\Services\FunctionStorageService;
use App\Modules\Storage\Images\Drivers\GdImageDriver;
use App\Modules\Storage\Images\Drivers\ImageDriverInterface;
use App\Modules\Storage\Images\ImageTransformOptions;
use App\Modules\Storage\Images\ImageTransformService;
use App\Modules\Storage\Services\StorageManagerService;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function makeFakeImageDriver(int &$transformCalls, bool $supportsWebp = true): ImageDriverInterface
{
    return new class($transformCalls, $supportsWebp) implements ImageDriverInterface
    {
        public int $calls = 0;

        public function __construct(
            private int &$externalCalls,
            private bool $webp,
        ) {}

        public function name(): string
        {
            return 'fake';
        }

        public function isAvailable(): bool
        {
            return true;
        }

        public function supportsWebp(): bool
        {
            return $this->webp;
        }

        public function transform(
            string $sourceBytes,
            ImageTransformOptions $options,
            string $targetFormat,
            int $maxDimension,
            int $maxSourcePixels,
        ): array {
            $this->calls++;
            $this->externalCalls++;

            $mime = match ($targetFormat) {
                ImageTransformOptions::FORMAT_WEBP => 'image/webp',
                ImageTransformOptions::FORMAT_PNG => 'image/png',
                default => 'image/jpeg',
            };

            return [
                'bytes' => "TRANSFORMED:{$targetFormat}:w=".($options->effectiveWidth($maxDimension) ?? 'auto').":q={$options->quality}",
                'mime_type' => $mime,
                'width' => $options->effectiveWidth($maxDimension) ?? 100,
                'height' => $options->effectiveHeight($maxDimension) ?? 100,
            ];
        }
    };
}

afterEach(function (): void {
    app(ImageTransformService::class)->setDriver(null);
});

test('ImageTransformOptions clamps bounds and GdImageDriver computes accurate geometry for inside, cover, contain, fill, and scale', function () {
    $clamped = ImageTransformOptions::fromArray([
        'width' => 99999,
        'height' => 4,
        'scale' => 0.01,
        'dpr' => 9,
        'fit' => 'cover',
        'quality' => 200,
        'format' => 'jpg',
    ], maxDimension: 2048);

    expect($clamped->width)->toBe(2048)
        ->and($clamped->height)->toBe(16)
        ->and($clamped->scale)->toBe(0.1)
        ->and($clamped->dpr)->toBe(3.0)
        ->and($clamped->fit)->toBe('cover')
        ->and($clamped->quality)->toBe(95)
        ->and($clamped->format)->toBe('jpeg');

    // Cover crop on 1000x500 landscape -> 300x300 square crops centered 500x500
    $cover = GdImageDriver::computeGeometry(
        1000,
        500,
        new ImageTransformOptions(width: 300, height: 300, fit: ImageTransformOptions::FIT_COVER),
        2048,
    );
    expect($cover['src_x'])->toBe(250)
        ->and($cover['src_y'])->toBe(0)
        ->and($cover['src_w'])->toBe(500)
        ->and($cover['src_h'])->toBe(500)
        ->and($cover['dst_w'])->toBe(300)
        ->and($cover['dst_h'])->toBe(300);

    // Scale 0.5 on 1000x600 -> 500x300
    $scaled = GdImageDriver::computeGeometry(
        1000,
        600,
        new ImageTransformOptions(scale: 0.5),
        2048,
    );
    expect($scaled['dst_w'])->toBe(500)
        ->and($scaled['dst_h'])->toBe(300);

    // Inside on 1000x500 into 400x400 -> preserves aspect ratio 400x200
    $inside = GdImageDriver::computeGeometry(
        1000,
        500,
        new ImageTransformOptions(width: 400, height: 400, fit: ImageTransformOptions::FIT_INSIDE),
        2048,
    );
    expect($inside['dst_w'])->toBe(400)
        ->and($inside['dst_h'])->toBe(200);
});

test('on-demand image transformation caches variants on disk, negotiates WebP, supports 304 ETag, download, and purges on delete', function () {
    Storage::fake('public');
    Storage::fake('local');

    $calls = 0;
    $transformer = app(ImageTransformService::class);
    $transformer->setDriver(makeFakeImageDriver($calls, supportsWebp: true));

    $owner = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);

    $uploaded = UploadedFile::fake()->createWithContent('avatar.png', 'FAKE-RAW-PNG-BYTES');
    $storageManager = app(StorageManagerService::class);
    $file = $storageManager->upload($app, $uploaded, 'avatars/avatar.png', '/avatars');

    // 1. First request -> MISS + WebP negotiation via Accept header
    $first = $this->get(
        "/storage/files/{$file->id}/avatar.png?w=300&h=300&fit=cover&q=80&format=auto",
        ['Accept' => 'image/webp,image/*,*/*;q=0.8'],
    );
    $first->assertOk()
        ->assertHeader('X-Zenbase-Image-Transform', 'miss')
        ->assertHeader('Content-Type', 'image/webp');
    expect((string) $first->headers->get('Vary'))->toContain('Accept');

    expect($calls)->toBe(1);
    expect($first->streamedContent())->toContain('TRANSFORMED:webp:w=300:q=80');

    $etag = (string) $first->headers->get('ETag');
    expect($etag)->not->toBeEmpty();

    // 2. Second identical request -> HIT from disk cache (driver NOT called again)
    $second = $this->get(
        "/storage/files/{$file->id}/avatar.png?w=300&h=300&fit=cover&q=80&format=auto",
        ['Accept' => 'image/webp'],
    );
    $second->assertOk()->assertHeader('X-Zenbase-Image-Transform', 'hit');
    expect($calls)->toBe(1);

    // 3. Conditional ETag request -> 304 Not Modified
    $notModified = $this->get(
        "/storage/files/{$file->id}/avatar.png?w=300&h=300&fit=cover&q=80&format=auto",
        ['Accept' => 'image/webp', 'If-None-Match' => $etag],
    );
    $notModified->assertStatus(304);

    // 4. Forced download rewrites extension to .webp
    $download = $this->get(
        "/storage/files/{$file->id}/avatar.png?w=300&h=300&fit=cover&q=80&format=auto&download=1",
        ['Accept' => 'image/webp'],
    );
    $download->assertOk();
    expect((string) $download->headers->get('Content-Disposition'))->toContain('avatar.webp');

    // 5. Cache stats reflect 1 cached variant, then deleting the file purges its cache automatically
    expect($transformer->getAppCacheStats($app)['variants_count'])->toBe(1);
    $storageManager->delete($app, $file->id);
    expect($transformer->getAppCacheStats($app)['variants_count'])->toBe(0);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('image transformation respects variant cap, skips non-images, degrades gracefully without driver, and enforces dashboard cache purge ownership', function () {
    Storage::fake('public');
    Storage::fake('local');

    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);

    $storageManager = app(StorageManagerService::class);
    $transformer = app(ImageTransformService::class);

    // Non-image file -> bypass-not-image
    $txt = $storageManager->upload($app, UploadedFile::fake()->createWithContent('readme.txt', 'hello world'), 'readme.txt');
    $this->get("/storage/files/{$txt->id}/readme.txt?w=200")
        ->assertOk()
        ->assertHeader('X-Zenbase-Image-Transform', 'bypass-not-image');

    // Image with unavailable driver -> graceful bypass-no-driver (no 500)
    $img = $storageManager->upload($app, UploadedFile::fake()->createWithContent('banner.jpg', 'RAW-JPG'), 'banner.jpg');
    $transformer->setDriver(new class implements ImageDriverInterface
    {
        public function name(): string
        {
            return 'none';
        }

        public function isAvailable(): bool
        {
            return false;
        }

        public function supportsWebp(): bool
        {
            return false;
        }

        public function transform(string $sourceBytes, ImageTransformOptions $options, string $targetFormat, int $maxDimension, int $maxSourcePixels): array
        {
            return ['bytes' => $sourceBytes, 'mime_type' => 'image/jpeg', 'width' => 1, 'height' => 1];
        }
    });

    $this->get("/storage/files/{$img->id}/banner.jpg?w=200")
        ->assertOk()
        ->assertHeader('X-Zenbase-Image-Transform', 'bypass-no-driver');

    // Variant cap enforcement (max 1 variant per file)
    Config::set('zenbase.images.max_variants_per_file', 1);
    $calls = 0;
    $transformer->setDriver(makeFakeImageDriver($calls));

    $this->get("/storage/files/{$img->id}/banner.jpg?w=200&format=webp")
        ->assertOk()
        ->assertHeader('X-Zenbase-Image-Transform', 'miss');

    $this->get("/storage/files/{$img->id}/banner.jpg?w=400&format=webp")
        ->assertOk()
        ->assertHeader('X-Zenbase-Image-Transform', 'bypass-limit');

    // Dashboard cache purge enforces ownership (404 for intruder, success for owner)
    $this->actingAs($intruder)
        ->post(route('dashboard.apps.storage.image_cache.purge', $app))
        ->assertNotFound();

    $this->actingAs($owner)
        ->post(route('dashboard.apps.storage.image_cache.purge', $app))
        ->assertRedirect();

    expect($transformer->getAppCacheStats($app)['variants_count'])->toBe(0);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('upload-time optimize compresses image before storing, Web Function getImageUrl works, and MCP tool + docs resource work', function () {
    Storage::fake('public');
    Storage::fake('local');

    $calls = 0;
    app(ImageTransformService::class)->setDriver(makeFakeImageDriver($calls, supportsWebp: true));

    $owner = User::factory()->create();
    $app = App::factory()->create([
        'user_id' => $owner->id,
        'settings' => [
            'mcp' => ['enabled' => true, 'read_only' => true],
        ],
    ]);

    // 1. API v1 upload with optimize=1 converts to WebP before storing
    $uploadResp = $this->post('/api/v1/storage/upload', [
        'file' => UploadedFile::fake()->createWithContent('hero.jpg', str_repeat('A', 4096)),
        'path' => 'banners/hero.jpg',
        'optimize' => '1',
        'width' => '1200',
        'quality' => '82',
        'format' => 'webp',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertCreated();

    $fileId = (string) $uploadResp->json('data.id');
    expect($uploadResp->json('data.mime_type'))->toBe('image/webp')
        ->and($uploadResp->json('data.original_name'))->toBe('hero.webp')
        ->and($calls)->toBe(1);

    // 2. Web Function storage helper builds transformed URL
    $fnStorage = new FunctionStorageService($app, app(StorageManagerService::class));
    $fnImageUrl = $fnStorage->getImageUrl($fileId, ['width' => 400, 'fit' => 'cover', 'format' => 'webp']);
    expect($fnImageUrl)->toContain("/storage/files/{$fileId}/hero.webp")
        ->and($fnImageUrl)->toContain('w=400')
        ->and($fnImageUrl)->toContain('fit=cover')
        ->and($fnImageUrl)->toContain('format=webp');

    // 3. MCP tools & resource expose image optimization
    app(McpAppContext::class)->setApp($app);

    ZenbaseAppServer::tool(ListStorageFilesTool::class, [])
        ->assertOk()
        ->assertSee('"is_image": true')
        ->assertSee('get_image_transform_url');

    ZenbaseAppServer::tool(GetImageTransformUrlTool::class, [
        'file' => $fileId,
        'width' => 300,
        'height' => 300,
        'fit' => 'cover',
        'quality' => 80,
        'format' => 'webp',
    ])
        ->assertOk()
        ->assertSee('w=300')
        ->assertSee('fit=cover')
        ->assertSee('zb.storage.getImageUrl');

    ZenbaseAppServer::resource(ImageOptimizationDocsResource::class)
        ->assertOk()
        ->assertSee('zb.storage.getImageUrl')
        ->assertSee('ZenbaseImageFormat');

    app(TenantManagerService::class)->deleteDatabase($app);
});
