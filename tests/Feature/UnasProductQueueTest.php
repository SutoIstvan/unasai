<?php

use App\Exceptions\UnasRateLimitException;
use App\Jobs\UploadProductsToUnas;
use App\Models\Category;
use App\Models\Product;
use App\Services\UnasProductQueue;
use App\Services\UnasRateLimiter;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
        'services.unas.vat' => '27%',
    ]);
});

function queueTestProduct(string $sku, array $attributes = []): Product
{
    $category = Category::firstOrCreate(['legacy_id' => 'cat'], ['name' => 'Cat', 'unas_id' => '500']);

    return Product::create([
        'cikkszam' => $sku,
        'termek_nev' => "Product {$sku}",
        'statusz' => '1',
        'brutto_ar' => 127,
        'kategoria' => $category->legacy_id,
        ...$attributes,
    ]);
}

test('rate limiter blocks calls over the hourly limit without recording them', function () {
    config(['services.unas.rate_limits' => ['global' => 100, 'getProduct:multi' => 2]]);
    $limiter = app(UnasRateLimiter::class);

    $limiter->attempt('getProduct', multi: true);
    $limiter->attempt('getProduct', multi: true);
    $limiter->attempt('getProduct'); // одиночный запрос — без отдельного лимита, только global

    expect(fn () => $limiter->attempt('getProduct', multi: true))
        ->toThrow(UnasRateLimitException::class)
        ->and($limiter->remaining('getProduct:multi'))->toBe(0)
        ->and($limiter->remaining('global'))->toBe(97);

    try {
        $limiter->attempt('getProduct', multi: true);
    } catch (UnasRateLimitException $exception) {
        expect($exception->retryAfter)->toBeGreaterThan(3500)->toBeLessThanOrEqual(3601);
    }
});

test('UNAS token is cached between client instances', function () {
    $logins = 0;
    Http::fake(function (Request $request) use (&$logins) {
        if (str_ends_with($request->url(), '/login')) {
            $logins++;

            return Http::response('<Params><Token>t</Token></Params>');
        }

        return Http::response('<StorageItems></StorageItems>');
    });

    app(\App\Services\UnasApiClient::class)->listStorageFiles('x');
    app(\App\Services\UnasApiClient::class)->listStorageFiles('x');

    expect($logins)->toBe(1);
});

test('a UNAS ban response pauses all further UNAS calls until the ban ends', function () {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-03 13:00:00', 'UTC'));
    $calls = 0;
    Http::fake(function (Request $request) use (&$calls) {
        $calls++;

        return str_ends_with($request->url(), '/login')
            ? Http::response('<Params><Token>t</Token></Params>')
            : Http::response('<Error>Too much getProduct query, IP is banned till 12.03.2026 15:01:59!</Error>', 400);
    });
    $client = app(\App\Services\UnasApiClient::class);

    expect(fn () => $client->listAllProducts())->toThrow(UnasRateLimitException::class);
    $callsAfterBan = $calls;

    // 15:01:59 по Будапешту = 14:01:59 UTC, +5 минут запаса
    expect(app(UnasRateLimiter::class)->banRemaining())->toBe(3719 + 300)
        ->and(fn () => $client->listStorageFiles('x'))->toThrow(UnasRateLimitException::class)
        ->and($calls)->toBe($callsAfterBan);

    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-03 14:07:00', 'UTC'));
    expect(app(UnasRateLimiter::class)->banRemaining())->toBeNull();
});

test('product batches share one cached getProduct index instead of querying per batch', function () {
    $a = queueTestProduct('A-1');
    $b = queueTestProduct('B-1');
    $getProductBodies = [];
    $setProductBodies = [];

    Http::fake(function (Request $request) use (&$getProductBodies, &$setProductBodies) {
        return match (true) {
            str_ends_with($request->url(), '/login') => Http::response('<Params><Token>t</Token></Params>'),
            str_ends_with($request->url(), '/getCategory') => Http::response('<Categories><Category><Id>500</Id><Name>Cat</Name><Parent><Id>0</Id></Parent></Category></Categories>'),
            str_ends_with($request->url(), '/getProduct') => (function () use ($request, &$getProductBodies) {
                $getProductBodies[] = $request->body();

                return Http::response('<Products><Product><Id>77</Id><Sku>B-1</Sku></Product></Products>');
            })(),
            str_ends_with($request->url(), '/setProduct') => (function () use ($request, &$setProductBodies) {
                $setProductBodies[] = $request->body();
                preg_match('~<Sku>([^<]+)</Sku>~', $request->body(), $m);

                return Http::response("<Products><Product><Sku>{$m[1]}</Sku><Status>ok</Status></Product></Products>");
            })(),
            default => Http::response('', 404),
        };
    });

    $service = app(\App\Services\UnasProductUploadService::class);
    $service->upload(Product::whereKey($a->id)->get());
    app(\App\Services\UnasProductUploadService::class)->upload(Product::whereKey($b->id)->get());
    app(\App\Services\UnasProductUploadService::class)->upload(Product::whereKey($a->id)->get());

    expect($getProductBodies)->toHaveCount(1)
        ->and($getProductBodies[0])->toContain('<ContentType>minimal</ContentType>')
        ->and($setProductBodies[0])->toContain('<Action>add</Action>')
        ->and($setProductBodies[1])->toContain('<Action>modify</Action><Id>77</Id><Sku>B-1</Sku>')
        // A-1 создан в первой пачке — индекс запомнил его, теперь modify по артикулу без ID
        ->and($setProductBodies[2])->toContain('<Action>modify</Action><Sku>A-1</Sku>');
});

test('dispatches products in batches and skips already queued ones', function () {
    Queue::fake();
    config(['services.unas.product_batch_size' => 2]);
    $products = collect(['A', 'B', 'C'])->map(fn (string $sku) => queueTestProduct($sku));
    queueTestProduct('D', ['unas_status' => Product::UNAS_QUEUED]);

    $result = app(UnasProductQueue::class)->dispatch(Product::query());

    expect($result['products'])->toBe(3)
        ->and($result['jobs'])->toBe(2)
        ->and(Product::where('unas_status', Product::UNAS_QUEUED)->count())->toBe(4);
    Queue::assertPushed(UploadProductsToUnas::class, 2);
    Queue::assertPushed(UploadProductsToUnas::class, fn ($job) => $job->productIds === $products->take(2)->pluck('id')->all());
});

test('job stores per-product UNAS status and error', function () {
    $ok = queueTestProduct('OK-1', ['unas_status' => Product::UNAS_QUEUED]);
    $bad = queueTestProduct('BAD-1', ['unas_status' => Product::UNAS_QUEUED]);

    Http::fake(fn (Request $request) => match (true) {
        str_ends_with($request->url(), '/login') => Http::response('<Params><Token>t</Token></Params>'),
        str_ends_with($request->url(), '/getCategory') => Http::response('<Categories><Category><Id>500</Id><Name>Cat</Name><Parent><Id>0</Id></Parent></Category></Categories>'),
        str_ends_with($request->url(), '/getProduct') => Http::response('<Products></Products>'),
        str_ends_with($request->url(), '/setProduct') => Http::response('<Products>'
            .'<Product><Sku>OK-1</Sku><Status>ok</Status></Product>'
            .'<Product><Sku>BAD-1</Sku><Status>error</Status><Error>Invalid data</Error></Product>'
            .'</Products>'),
        default => Http::response('', 404),
    });

    (new UploadProductsToUnas([$ok->id, $bad->id]))->handle(app(\App\Services\UnasProductUploadService::class));

    expect($ok->fresh()->unas_status)->toBe(Product::UNAS_UPLOADED)
        ->and($ok->fresh()->unas_uploaded_at)->not->toBeNull()
        ->and($bad->fresh()->unas_status)->toBe(Product::UNAS_ERROR)
        ->and($bad->fresh()->unas_error)->toBe('Invalid data');
});

test('image filenames are transliterated to characters UNAS accepts', function () {
    $product = queueTestProduct('F-1', [
        'kep_link' => 'https://www.florapack.hu/files/a/vízszuro-kőzet-011.jpg|https://www.florapack.hu/files/a/Névtelen-4.jpg'
            .'|https://www.florapack.hu/files/a/8711338800614_(1).jpg|https://www.florapack.hu/files/a/Nevtelen-4.jpg',
    ]);
    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = $request->body();

        return match (true) {
            str_ends_with($request->url(), '/login') => Http::response('<Params><Token>t</Token></Params>'),
            str_ends_with($request->url(), '/getCategory') => Http::response('<Categories><Category><Id>500</Id><Name>Cat</Name><Parent><Id>0</Id></Parent></Category></Categories>'),
            str_ends_with($request->url(), '/getProduct') => Http::response('<Products></Products>'),
            default => Http::response('<Products><Product><Sku>F-1</Sku><Status>ok</Status></Product></Products>'),
        };
    });

    app(\App\Services\UnasProductUploadService::class)->upload(Product::whereKey($product->id)->get());
    $setProduct = collect($bodies)->first(fn (string $body) => str_contains($body, '<Action>'));
    preg_match_all('~<Filename>([^<]*)</Filename>~', $setProduct, $m);

    expect($m[1])->each->toMatch('~^[A-Za-z0-9_-]+$~')
        ->and($setProduct)->toContain('<Filename>Nevtelen-4</Filename>')
        ->toContain('<Filename>Nevtelen-4-2</Filename>')
        ->toContain('<Filename>8711338800614_-1</Filename>');
});

test('a product rejected by UNAS does not fail the rest of the batch', function () {
    $ok = queueTestProduct('OK-1', ['unas_status' => Product::UNAS_QUEUED]);
    $bad = queueTestProduct('BAD-1', ['unas_status' => Product::UNAS_QUEUED]);
    $setProductCalls = 0;

    Http::fake(function (Request $request) use (&$setProductCalls) {
        if (str_ends_with($request->url(), '/setProduct')) {
            $setProductCalls++;

            return str_contains($request->body(), '<Sku>BAD-1</Sku>')
                ? Http::response('<Error>BAD-1: Filename: not allowed character</Error>', 400)
                : Http::response('<Products><Product><Sku>OK-1</Sku><Status>ok</Status></Product></Products>');
        }

        return match (true) {
            str_ends_with($request->url(), '/login') => Http::response('<Params><Token>t</Token></Params>'),
            str_ends_with($request->url(), '/getCategory') => Http::response('<Categories><Category><Id>500</Id><Name>Cat</Name><Parent><Id>0</Id></Parent></Category></Categories>'),
            default => Http::response('<Products></Products>'),
        };
    });

    (new UploadProductsToUnas([$ok->id, $bad->id]))->handle(app(\App\Services\UnasProductUploadService::class));

    expect($setProductCalls)->toBe(2)
        ->and($ok->fresh()->unas_status)->toBe(Product::UNAS_UPLOADED)
        ->and($bad->fresh()->unas_status)->toBe(Product::UNAS_ERROR)
        ->and($bad->fresh()->unas_error)->toContain('Filename: not allowed character');
});

test('job is released without calling UNAS when the rate limit is exhausted', function () {
    $product = queueTestProduct('A-1', ['unas_status' => Product::UNAS_QUEUED]);
    config(['services.unas.rate_limits' => ['getProduct:multi' => 0, 'getProduct' => 0]]);

    Http::fake(fn (Request $request) => str_ends_with($request->url(), '/login')
        ? Http::response('<Params><Token>t</Token></Params>')
        : Http::response('<Categories><Category><Id>500</Id><Name>Cat</Name><Parent><Id>0</Id></Parent></Category></Categories>'));

    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('release')->once()->withArgs(fn (int $delay) => $delay > 3600);
    $queueJob->shouldReceive('isReleased', 'isDeleted', 'hasFailed')->andReturn(false);

    $job = new UploadProductsToUnas([$product->id]);
    $job->setJob($queueJob);
    $job->handle(app(\App\Services\UnasProductUploadService::class));

    expect($product->fresh()->unas_status)->toBe(Product::UNAS_QUEUED);
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/setProduct')
        || str_ends_with($request->url(), '/getProduct'));
});
