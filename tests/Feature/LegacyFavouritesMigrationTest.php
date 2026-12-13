<?php

use App\Models\Customer;
use App\Models\LegacyProduct;
use App\Services\LegacyFavouritesMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

test('favourites are sent as replace by UNAS customer id; admins and deleted products are skipped', function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
        'database.connections.florapack' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    ]);
    DB::purge('florapack');
    Schema::connection('florapack')->create('ci_users_products', function (Blueprint $table) {
        $table->unsignedInteger('user_id');
        $table->unsignedInteger('product_id');
    });
    DB::connection('florapack')->table('ci_users_products')->insert([
        ['user_id' => 10, 'product_id' => 1],
        ['user_id' => 10, 'product_id' => 2],
        ['user_id' => 10, 'product_id' => 999], // товар удалён в старом шопе
        ['user_id' => 77, 'product_id' => 1],   // администратор — не перенесён
    ]);
    Customer::query()->forceCreate(['legacy_id' => 10, 'email' => 'a@example.com', 'unas_id' => 5001]);
    Customer::query()->forceCreate(['legacy_id' => 77, 'email' => 'admin@example.com', 'legacy_group_id' => 1]);
    LegacyProduct::query()->forceCreate(['legacy_id' => 1, 'legacy_version_id' => 11, 'sku' => 'SKU-1', 'name' => 'A', 'unas_id' => 1]);
    LegacyProduct::query()->forceCreate(['legacy_id' => 2, 'legacy_version_id' => 21, 'sku' => 'SKU-2', 'name' => 'B', 'unas_id' => 2]);
    // Вторая версия товара 2 — отдельный товар в UNAS, тоже в избранное
    LegacyProduct::query()->forceCreate(['legacy_id' => 2, 'legacy_version_id' => 22, 'sku' => 'SKU-2B', 'name' => 'B2', 'unas_id' => 3]);

    $bodies = [];
    Http::fake(function (Request $request) use (&$bodies) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        $bodies[] = $request->body();

        return Http::response('<Customers><Customer><Email>a@example.com</Email><Id>5001</Id><Status>ok</Status></Customer></Customers>');
    });

    $service = app(LegacyFavouritesMigrationService::class);

    expect($service->plan()['skipped'])->toBe(['customer' => 1, 'product' => 1])
        ->and($service->migrate())->toBe(['customers' => 1, 'items' => 3, 'errors' => []])
        ->and($bodies)->toHaveCount(1)
        ->and($bodies[0])->toContain('<Action>modify</Action><Id>5001</Id><Email>a@example.com</Email>'
            .'<Favourites><Operation>replace</Operation><Items><Item><Sku>SKU-1</Sku></Item><Item><Sku>SKU-2</Sku></Item><Item><Sku>SKU-2B</Sku></Item></Items></Favourites>')
        ->and($bodies[0])->not->toContain('admin@example.com')
        // Ничего, кроме избранного, не перезаписываем (баллы, адреса, подписка)
        ->and($bodies[0])->not->toContain('PointsAccount')
        ->and($bodies[0])->not->toContain('Newsletter');
});
