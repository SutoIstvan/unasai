<?php

use App\Exceptions\UnasApiException;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductParameter;
use App\Services\UnasApiClient;
use App\Services\UnasProductUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('uploads selected products with mapped category and linked UNAS product ID', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
        'services.unas.vat' => '27%',
    ]);

    $category = Category::create([
        'legacy_id' => 'local-category',
        'name' => 'Test category',
        'unas_id' => '285285',
    ]);
    $relatedProduct = Product::create([
        'csv_id' => 22,
        'cikkszam' => 'RELATED-1',
        'termek_nev' => 'Related product',
        'statusz' => '1',
        'netto_ar' => 100,
        'brutto_ar' => 127,
        'kategoria' => $category->legacy_id,
    ]);
    $product = Product::create([
        'csv_id' => 11,
        'additional_products' => [$relatedProduct->csv_id],
        'cikkszam' => 'MAIN-1',
        'termek_nev' => 'Main product',
        'statusz' => '1',
        'netto_ar' => 0,
        'brutto_ar' => 127,
        'kategoria' => $category->legacy_id,
    ]);

    $requests = [];
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = $request;

        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>test-token</Token></Params>');
        }

        if (str_ends_with($request->url(), '/getCategory')) {
            return Http::response(
                '<Categories><Category><Id>285285</Id><Name>Test category</Name><Parent><Id>0</Id></Parent></Category></Categories>'
            );
        }

        if (str_ends_with($request->url(), '/getProduct')) {
            return Http::response(
                '<Products><Product><Sku>RELATED-1</Sku><Id>77</Id></Product></Products>'
            );
        }

        if (str_ends_with($request->url(), '/setProduct')) {
            return Http::response(
                '<Products><Product><Sku>MAIN-1</Sku><Status>ok</Status></Product></Products>'
            );
        }

        return Http::response('', 404);
    });

    $result = app(UnasProductUploadService::class)->upload(
        Product::query()->whereKey($product->id)->get(),
    );

    expect($result['created'])->toBe(1)
        ->and($result['updated'])->toBe(0)
        ->and($result['failed'])->toBe(0)
        ->and(count($requests))->toBe(4)
        ->and($requests[3]->body())->toContain('<Action>add</Action>')
        ->and($requests[3]->body())->toContain('<Category><Type>base</Type><Id>285285</Id></Category>')
        ->and($requests[3]->body())->toContain('<Net>100</Net><Gross>127</Gross>')
        ->and($requests[3]->body())->toContain('<AdditionalProducts><Product><Id>77</Id><Sku>RELATED-1</Sku><Name>Related product</Name></Product></AdditionalProducts>');
});

test('updates existing products and prevents zero-price products from becoming buyable', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
        'services.unas.vat' => '27%',
    ]);

    $category = Category::create([
        'legacy_id' => 'local-category',
        'name' => 'Test category',
        'unas_id' => '285285',
    ]);
    $product = Product::create([
        'cikkszam' => 'MAIN-2',
        'termek_nev' => 'Zero price product',
        'statusz' => '1',
        'netto_ar' => 0,
        'brutto_ar' => 0,
        'kategoria' => $category->legacy_id,
    ]);

    $requests = [];
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = $request;

        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>test-token</Token></Params>');
        }

        if (str_ends_with($request->url(), '/getCategory')) {
            return Http::response(
                '<Categories><Category><Id>285285</Id><Name>Test category</Name><Parent><Id>0</Id></Parent></Category></Categories>'
            );
        }

        if (str_ends_with($request->url(), '/getProduct')) {
            return Http::response(
                '<Products><Product><Sku>MAIN-2</Sku><Id>55</Id></Product></Products>'
            );
        }

        if (str_ends_with($request->url(), '/setProduct')) {
            return Http::response(
                '<Products><Product><Sku>MAIN-2</Sku><Status>ok</Status></Product></Products>'
            );
        }

        return Http::response('', 404);
    });

    $result = app(UnasProductUploadService::class)->upload(
        Product::query()->whereKey($product->id)->get(),
    );

    expect($result['updated'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($result['warnings'])->toContain('MAIN-2: нулевая цена — установлен статус «активен, не продаётся».')
        ->and($requests[3]->body())->toContain('<Action>modify</Action>')
        ->and($requests[3]->body())->toContain('<Id>55</Id>')
        ->and($requests[3]->body())->toContain('<Value>3</Value>');
});

test('uploads product parameters to UNAS', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
        'services.unas.vat' => '27%',
    ]);

    $category = Category::create([
        'legacy_id' => 'parameter-category',
        'name' => 'Parameter category',
        'unas_id' => '285285',
    ]);
    $product = Product::create([
        'cikkszam' => 'PARAM-1',
        'termek_nev' => 'Product with parameters',
        'statusz' => '1',
        'netto_ar' => 100,
        'brutto_ar' => 127,
        'kategoria' => $category->legacy_id,
    ]);

    foreach ([
        ['Rendelési egység', 'text', 'db'],
        ['Súly', 'text', '1.5 kg'],
        ['Gyártó', 'text', 'Test manufacturer'],
        ['Elérhetőség', 'text', '2-3 nap'],
        ['Numeric parameter', 'number', '2'],
    ] as [$name, $type, $value]) {
        ProductParameter::create([
            'product_id' => $product->id,
            'parameter_name' => $name,
            'parameter_type' => $type,
            'parameter_value' => $value,
        ]);
    }

    $requests = [];
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = $request;

        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>test-token</Token></Params>');
        }

        if (str_ends_with($request->url(), '/getCategory')) {
            return Http::response(
                '<Categories><Category><Id>285285</Id><Name>Parameter category</Name><Parent><Id>0</Id></Parent></Category></Categories>'
            );
        }

        if (str_ends_with($request->url(), '/getProduct')) {
            return Http::response('<Products></Products>');
        }

        if (str_ends_with($request->url(), '/setProduct')) {
            return Http::response(
                '<Products><Product><Sku>PARAM-1</Sku><Status>ok</Status></Product></Products>'
            );
        }

        return Http::response('', 404);
    });

    $result = app(UnasProductUploadService::class)->upload(
        Product::query()->whereKey($product->id)->get(),
    );

    $xml = $requests[3]->body();

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($xml)->toContain('<Params>')
        ->and($xml)->toContain('<Param><Type>text</Type><Name>Rendelési egység</Name><Value>db</Value></Param>')
        ->and($xml)->toContain('<Param><Type>text</Type><Name>Súly</Name><Value>1.5 kg</Value></Param>')
        ->and($xml)->toContain('<Param><Type>text</Type><Name>Gyártó</Name><Value>Test manufacturer</Value></Param>')
        ->and($xml)->toContain('<Param><Type>text</Type><Name>Elérhetőség</Name><Value>2-3 nap</Value></Param>')
        ->and($xml)->toContain('<Param><Type>num</Type><Name>Numeric parameter</Name><Value>2</Value></Param>');
});

test('fails clearly when the UNAS API key is missing', function () {
    config([
        'services.unas.api_key' => null,
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
    ]);
    Http::fake();

    expect(fn () => app(UnasApiClient::class)->findProducts(['MAIN-3']))
        ->toThrow(UnasApiException::class, 'UNAS_API_KEY');

    Http::assertNothingSent();
});

test('includes the UNAS error message when setProduct returns HTTP 400', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
    ]);

    Http::fake(function (Request $request) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>test-token</Token></Params>');
        }

        if (str_ends_with($request->url(), '/setProduct')) {
            return Http::response(['ErrorMessage' => 'Invalid product data'], 400);
        }

        return Http::response('', 404);
    });

    expect(fn () => app(UnasApiClient::class)->setProducts([
        ['action' => 'add', 'sku' => 'MAIN-4', 'name' => 'Product'],
    ]))->toThrow(UnasApiException::class, 'HTTP 400: Invalid product data');
});

test('creates missing UNAS categories and saves their IDs locally before uploading', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
    ]);

    $category = Category::create([
        'legacy_id' => 'unmapped-category',
        'name' => 'Unmapped category',
    ]);
    $product = Product::create([
        'cikkszam' => 'MAIN-4',
        'termek_nev' => 'Unmapped category product',
        'netto_ar' => 100,
        'brutto_ar' => 127,
        'kategoria' => $category->legacy_id,
    ]);

    $requests = [];
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = $request;

        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>test-token</Token></Params>');
        }

        if (str_ends_with($request->url(), '/getCategory')) {
            return Http::response('<Categories></Categories>');
        }

        if (str_ends_with($request->url(), '/setCategory')) {
            return Http::response(
                '<Categories><Category><Id>901</Id><Status>ok</Status></Category></Categories>'
            );
        }

        if (str_ends_with($request->url(), '/getProduct')) {
            return Http::response('<Products></Products>');
        }

        if (str_ends_with($request->url(), '/setProduct')) {
            return Http::response(
                '<Products><Product><Sku>MAIN-4</Sku><Status>ok</Status></Product></Products>'
            );
        }

        return Http::response('', 404);
    });

    $result = app(UnasProductUploadService::class)->upload(
        Product::query()->whereKey($product->id)->get(),
    );

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($category->fresh()->unas_id)->toBe('901')
        ->and(count($requests))->toBe(5)
        ->and($requests[1]->body())->toContain('<Name>Unmapped category</Name><Parent>0</Parent>')
        ->and($requests[2]->body())->toContain('<Action>add</Action><Name>Unmapped category</Name><Parent><Id>0</Id></Parent><Display><Page>yes</Page><Menu>yes</Menu></Display>')
        ->and($requests[4]->body())->toContain('<Category><Type>base</Type><Id>901</Id></Category>');
});

test('reuses an existing exact UNAS category instead of creating a duplicate', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
    ]);

    $category = Category::create([
        'legacy_id' => 'existing-category',
        'name' => 'Existing category',
    ]);
    $product = Product::create([
        'cikkszam' => 'MAIN-5',
        'termek_nev' => 'Existing category product',
        'netto_ar' => 100,
        'brutto_ar' => 127,
        'kategoria' => $category->legacy_id,
    ]);

    $requests = [];
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = $request;

        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>test-token</Token></Params>');
        }

        if (str_ends_with($request->url(), '/getCategory')) {
            return Http::response(
                '<Categories><Category><Id>902</Id><Name>Existing category</Name><Parent><Id>0</Id></Parent></Category></Categories>'
            );
        }

        if (str_ends_with($request->url(), '/getProduct')) {
            return Http::response('<Products></Products>');
        }

        if (str_ends_with($request->url(), '/setProduct')) {
            return Http::response(
                '<Products><Product><Sku>MAIN-5</Sku><Status>ok</Status></Product></Products>'
            );
        }

        return Http::response('', 404);
    });

    $result = app(UnasProductUploadService::class)->upload(
        Product::query()->whereKey($product->id)->get(),
    );

    expect($result['created'])->toBe(1)
        ->and($category->fresh()->unas_id)->toBe('902')
        ->and(count($requests))->toBe(5)
        ->and($requests[4]->body())->toContain('<Category><Type>base</Type><Id>902</Id></Category>');
});

test('creates missing parent categories before their child category', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
    ]);

    $parent = Category::create([
        'legacy_id' => 'parent-category',
        'name' => 'Parent category',
    ]);
    $category = Category::create([
        'legacy_id' => 'child-category',
        'parent_id' => $parent->id,
        'name' => 'Child category',
    ]);
    $product = Product::create([
        'cikkszam' => 'MAIN-6',
        'termek_nev' => 'Nested category product',
        'netto_ar' => 100,
        'brutto_ar' => 127,
        'kategoria' => $category->legacy_id,
    ]);

    $requests = [];
    $categoryLookups = 0;
    $categoryCreates = 0;
    Http::fake(function (Request $request) use (&$requests, &$categoryLookups, &$categoryCreates) {
        $requests[] = $request;

        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>test-token</Token></Params>');
        }

        if (str_ends_with($request->url(), '/getCategory')) {
            $categoryLookups++;

            return Http::response('<Categories></Categories>');
        }

        if (str_ends_with($request->url(), '/setCategory')) {
            $categoryCreates++;
            $id = $categoryCreates === 1 ? 903 : 904;

            return Http::response(
                "<Categories><Category><Id>{$id}</Id><Status>ok</Status></Category></Categories>"
            );
        }

        if (str_ends_with($request->url(), '/getProduct')) {
            return Http::response('<Products></Products>');
        }

        if (str_ends_with($request->url(), '/setProduct')) {
            return Http::response(
                '<Products><Product><Sku>MAIN-6</Sku><Status>ok</Status></Product></Products>'
            );
        }

        return Http::response('', 404);
    });

    $result = app(UnasProductUploadService::class)->upload(
        Product::query()->whereKey($product->id)->get(),
    );

    expect($result['created'])->toBe(1)
        ->and($parent->fresh()->unas_id)->toBe('903')
        ->and($category->fresh()->unas_id)->toBe('904')
        ->and($categoryLookups)->toBe(2)
        ->and($categoryCreates)->toBe(2)
        ->and($requests[2]->body())->toContain('<Name>Parent category</Name><Parent><Id>0</Id></Parent>')
        ->and($requests[4]->body())->toContain('<Name>Child category</Name><Parent><Id>903</Id></Parent>')
        ->and($requests[6]->body())->toContain('<Category><Type>base</Type><Id>904</Id></Category>');
});

test('omits the Categories placeholder and moves its mapped child to the UNAS root', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
    ]);

    $root = Category::create([
        'legacy_id' => 'categories-root',
        'name' => 'Categories',
        'unas_id' => '700',
    ]);
    $category = Category::create([
        'legacy_id' => 'actual-category',
        'parent_id' => $root->id,
        'name' => 'Actual category',
        'unas_id' => '701',
    ]);
    $product = Product::create([
        'cikkszam' => 'MAIN-7',
        'termek_nev' => 'Product in actual category',
        'netto_ar' => 100,
        'brutto_ar' => 127,
        'kategoria' => $category->legacy_id,
    ]);

    $requests = [];
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = $request;

        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>test-token</Token></Params>');
        }

        if (str_ends_with($request->url(), '/getCategory')) {
            return Http::response(
                '<Categories><Category><Id>701</Id><Name>Actual category</Name><Parent><Id>700</Id></Parent></Category></Categories>'
            );
        }

        if (str_ends_with($request->url(), '/setCategory')) {
            return Http::response(
                '<Categories><Category><Id>701</Id><Status>ok</Status></Category></Categories>'
            );
        }

        if (str_ends_with($request->url(), '/getProduct')) {
            return Http::response('<Products></Products>');
        }

        if (str_ends_with($request->url(), '/setProduct')) {
            return Http::response(
                '<Products><Product><Sku>MAIN-7</Sku><Status>ok</Status></Product></Products>'
            );
        }

        return Http::response('', 404);
    });

    $result = app(UnasProductUploadService::class)->upload(
        Product::query()->whereKey($product->id)->get(),
    );

    expect($result['created'])->toBe(1)
        ->and($root->fresh()->unas_id)->toBe('700')
        ->and($category->fresh()->unas_id)->toBe('701')
        ->and(count($requests))->toBe(5)
        ->and($requests[2]->body())->toContain('<Action>modify</Action><Id>701</Id><Parent><Id>0</Id></Parent>')
        ->and($requests[4]->body())->toContain('<Category><Type>base</Type><Id>701</Id></Category>')
        ->and($requests[4]->body())->not->toContain('<Id>700</Id>');
});

test('recreates a local category whose saved UNAS ID no longer exists', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
    ]);

    $category = Category::create([
        'legacy_id' => 'stale-category',
        'name' => 'Stale mapped category',
        'unas_id' => '926659',
    ]);
    $product = Product::create([
        'cikkszam' => 'MAIN-8',
        'termek_nev' => 'Stale mapping product',
        'netto_ar' => 100,
        'brutto_ar' => 127,
        'kategoria' => $category->legacy_id,
    ]);

    $requests = [];
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = $request;
        $body = $request->body();

        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>test-token</Token></Params>');
        }

        if (str_ends_with($request->url(), '/getCategory')) {
            if (str_contains($body, '<Id>926659</Id>')) {
                return Http::response('<Categories></Categories>');
            }

            return Http::response('<Categories></Categories>');
        }

        if (str_ends_with($request->url(), '/setCategory')) {
            return Http::response(
                '<Categories><Category><Id>926660</Id><Status>ok</Status></Category></Categories>'
            );
        }

        if (str_ends_with($request->url(), '/getProduct')) {
            return Http::response('<Products></Products>');
        }

        if (str_ends_with($request->url(), '/setProduct')) {
            return Http::response(
                '<Products><Product><Sku>MAIN-8</Sku><Status>ok</Status></Product></Products>'
            );
        }

        return Http::response('', 404);
    });

    $result = app(UnasProductUploadService::class)->upload(
        Product::query()->whereKey($product->id)->get(),
    );

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($category->fresh()->unas_id)->toBe('926660')
        ->and(count($requests))->toBe(6)
        ->and($requests[3]->body())->toContain('<Action>add</Action><Name>Stale mapped category</Name>')
        ->and($requests[5]->body())->toContain('<Category><Type>base</Type><Id>926660</Id></Category>');
});
