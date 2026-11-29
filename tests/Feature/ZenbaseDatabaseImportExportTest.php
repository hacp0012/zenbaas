<?php

use App\Models\App;
use App\Models\User;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

test('app owner can access database import export page and other users get 404', function () {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);

    $this->actingAs($owner)
        ->get("/dashboard/apps/{$app->id}/database/import-export")
        ->assertOk();

    $this->actingAs($intruder)
        ->get("/dashboard/apps/{$app->id}/database/import-export")
        ->assertNotFound();

    $this->actingAs($intruder)
        ->get("/dashboard/apps/{$app->id}/database/export?collections[]=products")
        ->assertNotFound();

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('selective json export includes only selected collections and respects schema flag', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);

    $tenantManager = app(TenantManagerService::class);
    $engine = app(NoSqlDatabaseEngine::class);
    $tenantManager->connect($app);

    $engine->createCollection('products', [
        'strict' => false,
        'fields' => [
            ['name' => 'sku', 'type' => 'string', 'required' => true],
            ['name' => 'price', 'type' => 'number', 'required' => true],
        ],
    ]);
    $engine->create('products', ['sku' => 'SKU-001', 'price' => 49.9], 'prod-1');
    $engine->create('todos', ['title' => 'Private task', 'done' => false], 'todo-1');

    // Export only "products" with schema
    $response = $this->actingAs($owner)
        ->get("/dashboard/apps/{$app->id}/database/export?collections[]=products&include_schemas=1");

    $response->assertOk();
    $decoded = json_decode($response->streamedContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['format'])->toBe('zenbase-database-export');
    expect($decoded['collections_count'])->toBe(1);
    expect($decoded['records_count'])->toBe(1);
    expect($decoded['collections'][0]['name'])->toBe('products');
    expect($decoded['collections'][0]['schema']['fields'])->toHaveCount(2);
    expect($decoded['collections'][0]['records'][0]['id'])->toBe('prod-1');
    expect($decoded['collections'][0]['records'][0]['data']['sku'])->toBe('SKU-001');

    // Export without schemas
    $withoutSchemaResponse = $this->actingAs($owner)
        ->get("/dashboard/apps/{$app->id}/database/export?collections[]=products&include_schemas=0");

    $withoutSchemaResponse->assertOk();
    $withoutSchema = json_decode($withoutSchemaResponse->streamedContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($withoutSchema['collections'][0]['schema'])->toBeNull();

    $tenantManager->deleteDatabase($app);
});

test('import preview detects existing collections, schema overlaps, and duplicate records by id, field, and content', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);

    $tenantManager = app(TenantManagerService::class);
    $engine = app(NoSqlDatabaseEngine::class);
    $tenantManager->connect($app);

    $engine->createCollection('products', [
        'strict' => false,
        'fields' => [
            ['name' => 'sku', 'type' => 'string', 'required' => true],
            ['name' => 'price', 'type' => 'number', 'required' => true],
        ],
    ]);
    $engine->create('products', ['sku' => 'SKU-100', 'price' => 25], 'prod-100');
    $engine->create('products', ['sku' => 'SKU-200', 'price' => 40], 'prod-200');

    $importPayload = json_encode([
        'format' => 'zenbase-database-export',
        'version' => 1,
        'collections' => [
            [
                'name' => 'products',
                'schema' => [
                    'strict' => false,
                    'fields' => [
                        ['name' => 'sku', 'type' => 'string', 'required' => true],
                        ['name' => 'price', 'type' => 'string', 'required' => false],
                        ['name' => 'category', 'type' => 'string', 'required' => false],
                    ],
                ],
                'records' => [
                    // Duplicate by ID
                    ['id' => 'prod-100', 'data' => ['sku' => 'SKU-100-DIFF', 'price' => 99]],
                    // Duplicate by selected field "sku" (different ID and price)
                    ['id' => 'prod-999', 'data' => ['sku' => 'SKU-200', 'price' => 45]],
                    // Brand new record
                    ['id' => 'prod-300', 'data' => ['sku' => 'SKU-300', 'price' => 60]],
                    // Duplicate by identical content within the same file
                    ['id' => 'prod-301', 'data' => ['sku' => 'SKU-300', 'price' => 60]],
                ],
            ],
            [
                'name' => 'customers',
                'schema' => null,
                'records' => [
                    ['id' => 'cust-1', 'data' => ['email' => 'alice@example.test']],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $file = UploadedFile::fake()->createWithContent('backup.json', $importPayload);

    $response = $this->actingAs($owner)
        ->postJson("/dashboard/apps/{$app->id}/database/import/preview", [
            'file' => $file,
            'dedupe_by_content' => true,
            'dedupe_fields' => json_encode(['products' => ['sku']]),
        ]);

    $response->assertOk()
        ->assertJsonPath('summary.collections_count', 2)
        ->assertJsonPath('summary.existing_collections_count', 1)
        ->assertJsonPath('summary.new_collections_count', 1)
        ->assertJsonPath('summary.incoming_records_count', 5)
        ->assertJsonPath('summary.duplicate_records_count', 3)
        ->assertJsonPath('summary.new_records_count', 2);

    $productsAnalysis = collect($response->json('collections'))->firstWhere('name', 'products');
    expect($productsAnalysis['exists'])->toBeTrue();
    expect($productsAnalysis['duplicate_id_count'])->toBe(1);
    expect($productsAnalysis['duplicate_field_count'])->toBe(2); // prod-999 (SKU-200) + prod-301 (SKU-300)
    expect($productsAnalysis['duplicate_content_count'])->toBe(1); // prod-301 matches prod-300
    expect($productsAnalysis['schema_analysis']['duplicate_fields'])->toEqualCanonicalizing(['sku', 'price']);
    expect($productsAnalysis['schema_analysis']['new_fields'])->toBe(['category']);
    expect($productsAnalysis['schema_analysis']['conflicting_fields'])->toHaveCount(1);

    $tenantManager->deleteDatabase($app);
});

test('import execution skips duplicates by id, unique fields, and content while merging schema fields without duplicates', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);

    $tenantManager = app(TenantManagerService::class);
    $engine = app(NoSqlDatabaseEngine::class);
    $tenantManager->connect($app);

    $engine->createCollection('products', [
        'strict' => false,
        'fields' => [
            ['name' => 'sku', 'type' => 'string', 'required' => true],
        ],
    ]);
    $engine->create('products', ['sku' => 'SKU-1', 'name' => 'Original'], 'prod-1');

    $payload = json_encode([
        'format' => 'zenbase-database-export',
        'version' => 1,
        'collections' => [
            [
                'name' => 'products',
                'schema' => [
                    'strict' => false,
                    'fields' => [
                        ['name' => 'sku', 'type' => 'string', 'required' => true],
                        ['name' => 'name', 'type' => 'string', 'required' => false],
                    ],
                ],
                'records' => [
                    ['id' => 'prod-1', 'data' => ['sku' => 'SKU-1', 'name' => 'Changed']],
                    ['id' => 'prod-dup-field', 'data' => ['sku' => 'SKU-1', 'name' => 'Other name']],
                    ['id' => 'prod-2', 'data' => ['sku' => 'SKU-2', 'name' => 'Keyboard']],
                    ['id' => 'prod-2-same-content', 'data' => ['sku' => 'SKU-2', 'name' => 'Keyboard']],
                ],
            ],
            [
                'name' => 'ignored_collection',
                'records' => [
                    ['id' => 'x-1', 'data' => ['label' => 'Should not import']],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $file = UploadedFile::fake()->createWithContent('import.json', $payload);

    $response = $this->actingAs($owner)
        ->post("/dashboard/apps/{$app->id}/database/import", [
            'file' => $file,
            'selected_collections' => ['products'],
            'collection_conflict_mode' => 'merge',
            'schema_conflict_mode' => 'merge_fields',
            'record_duplicate_mode' => 'skip',
            'dedupe_by_content' => true,
            'dedupe_fields' => json_encode(['products' => ['sku']]),
        ]);

    $response->assertRedirect("/dashboard/apps/{$app->id}/database/import-export");
    $response->assertSessionHas('importReport');

    $tenantManager->connect($app);

    // Only "products" was selected; "ignored_collection" must not exist
    $collectionNames = collect($engine->listCollections())->pluck('name')->all();
    expect($collectionNames)->toBe(['products']);

    // Schema merged without duplicating "sku"
    $schema = $engine->getCollectionSchema('products');
    expect(collect($schema['fields'])->pluck('name')->all())->toBe(['sku', 'name']);

    // Only prod-1 (untouched) + prod-2 (inserted) should exist
    expect($engine->count('products'))->toBe(2);
    expect($engine->find('products', 'prod-1')['data']['name'])->toBe('Original');
    expect($engine->find('products', 'prod-2')['data']['sku'])->toBe('SKU-2');

    $tenantManager->deleteDatabase($app);
});

test('import execution supports overwriting duplicate records and skipping existing collections', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);

    $tenantManager = app(TenantManagerService::class);
    $engine = app(NoSqlDatabaseEngine::class);
    $tenantManager->connect($app);

    $engine->create('products', ['sku' => 'SKU-1', 'name' => 'Old Name'], 'prod-1');

    $payload = json_encode([
        'products' => [
            ['id' => 'prod-1', 'sku' => 'SKU-1', 'name' => 'Updated Name'],
        ],
    ], JSON_THROW_ON_ERROR);

    // 1. collection_conflict_mode = skip keeps existing untouched
    $this->actingAs($owner)
        ->post("/dashboard/apps/{$app->id}/database/import", [
            'file' => UploadedFile::fake()->createWithContent('skip.json', $payload),
            'collection_conflict_mode' => 'skip',
        ])
        ->assertRedirect();

    $tenantManager->connect($app);
    expect($engine->find('products', 'prod-1')['data']['name'])->toBe('Old Name');

    // 2. collection_conflict_mode = merge + record_duplicate_mode = overwrite updates existing record
    $this->actingAs($owner)
        ->post("/dashboard/apps/{$app->id}/database/import", [
            'file' => UploadedFile::fake()->createWithContent('overwrite.json', $payload),
            'collection_conflict_mode' => 'merge',
            'record_duplicate_mode' => 'overwrite',
        ])
        ->assertRedirect();

    $tenantManager->connect($app);
    expect($engine->find('products', 'prod-1')['data']['name'])->toBe('Updated Name');
    expect($engine->count('products'))->toBe(1);

    $tenantManager->deleteDatabase($app);
});
