<?php

use App\Models\Category;
use App\Services\UnasCategoryUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('uploads new categories and imports their configured image URLs', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
        'services.unas.image_hosts' => ['florapack.hu'],
    ]);

    $category = Category::create([
        'legacy_id' => 'category-with-image',
        'name' => 'Garden pond',
        'image_url' => 'https://www.florapack.hu/category.jpg',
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
            return Http::response('<Categories><Category><Id>933</Id><Status>ok</Status></Category></Categories>');
        }

        return Http::response('', 404);
    });

    $result = app(UnasCategoryUploadService::class)->upload(
        Category::query()->whereKey($category->getKey())->get(),
    );

    expect($result['created'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($category->fresh()->unas_id)->toBe('933')
        ->and($requests[2]->body())
        ->toContain('<Image><Import><Url>https://www.florapack.hu/category.jpg</Url></Import></Image>');
});

test('updates existing UNAS categories with their configured image URLs', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
        'services.unas.image_hosts' => ['florapack.hu'],
    ]);

    $category = Category::create([
        'legacy_id' => 'existing-category',
        'name' => 'Existing category',
        'unas_id' => '934',
        'image_url' => 'https://www.florapack.hu/existing.jpg',
    ]);

    $requests = [];
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = $request;

        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>test-token</Token></Params>');
        }

        if (str_ends_with($request->url(), '/getCategory')) {
            return Http::response(
                '<Categories><Category><Id>934</Id><Parent><Id>0</Id></Parent></Category></Categories>'
            );
        }

        if (str_ends_with($request->url(), '/setCategory')) {
            return Http::response('<Categories><Category><Id>934</Id><Status>ok</Status></Category></Categories>');
        }

        return Http::response('', 404);
    });

    $result = app(UnasCategoryUploadService::class)->upload(
        Category::query()->whereKey($category->getKey())->get(),
    );

    expect($result['updated'])->toBe(1)
        ->and($result['failed'])->toBe(0)
        ->and($requests[2]->body())
        ->toContain('<Action>modify</Action><Id>934</Id>')
        ->toContain('<Image><Import><Url>https://www.florapack.hu/existing.jpg</Url></Import></Image>');
});
