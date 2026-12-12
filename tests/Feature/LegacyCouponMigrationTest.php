<?php

use App\Models\LegacyCategory;
use App\Services\LegacyCouponMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
        'database.connections.florapack' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    ]);
    DB::purge('florapack');

    Schema::connection('florapack')->create('ci_coupons', function (Blueprint $table) {
        $table->unsignedInteger('id');
        $table->string('name');
        $table->unsignedTinyInteger('type');
        $table->string('code');
        $table->decimal('discount', 10, 2);
        $table->unsignedInteger('minimum_order');
        $table->dateTime('start')->nullable();
        $table->dateTime('expire')->nullable();
        $table->unsignedInteger('limit_per_coupon');
        $table->unsignedInteger('limit_per_user');
        $table->boolean('restrict_to_categories');
        $table->boolean('active');
    });
    Schema::connection('florapack')->create('ci_coupon_restrictions', function (Blueprint $table) {
        $table->unsignedInteger('coupon_id');
        $table->unsignedInteger('category_id');
    });

    $row = ['type' => 2, 'minimum_order' => 5000, 'start' => null, 'expire' => null, 'limit_per_coupon' => 1, 'limit_per_user' => 1, 'restrict_to_categories' => 0, 'active' => 1];
    DB::connection('florapack')->table('ci_coupons')->insert([
        ['id' => 633, 'name' => 'Török Anikó', 'code' => 'B8F658156C', 'discount' => 50000] + $row,
        ['id' => 438, 'name' => 'Veronika', 'code' => '406A2334CD', 'discount' => 10000, 'restrict_to_categories' => 1,
            'start' => '2020-12-11 00:00:00', 'expire' => '2022-12-12 00:00:00', 'limit_per_coupon' => 0, 'limit_per_user' => 0] + $row,
        ['id' => 900, 'name' => 'Pont beváltás', 'code' => 'REWARDS_ABC', 'discount' => 300] + $row,
    ]);
    DB::connection('florapack')->table('ci_coupon_restrictions')->insert(['coupon_id' => 438, 'category_id' => 2]);
    LegacyCategory::query()->forceCreate(['legacy_id' => 2, 'name' => 'Kerti tó', 'unas_id' => 948439]);
});

test('commercial coupons are sent with their limits, dates and category restriction; REWARDS_ coupons are skipped', function () {
    $bodies = [];

    Http::fake(function (Request $request) use (&$bodies) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        $bodies[] = $request->body();

        return Http::response('<Coupons><Coupon><Id>406A2334CD</Id><Action>add</Action><Status>ok</Status></Coupon>'
            .'<Coupon><Id>B8F658156C</Id><Action>add</Action><Status>ok</Status></Coupon></Coupons>');
    });

    $results = app(LegacyCouponMigrationService::class)->migrate();
    $xml = $bodies[0];

    expect($results)->toBe(['406A2334CD' => null, 'B8F658156C' => null])
        ->and($bodies)->toHaveCount(1)
        ->and($xml)->not->toContain('REWARDS_')
        // 50 000 Ft на весь заказ, 1 использование, без срока (без Dates: «- … -» UNAS отклоняет)
        ->and($xml)->toMatch('~<Id>B8F658156C</Id><BaseType>total</BaseType><Type>amount</Type><Template>no</Template><Value>50000</Value>'
            .'<MaxUsabilityInOrders>1</MaxUsabilityInOrders>~')
        ->and($xml)->toContain('<MinimumOrderValue>5000</MinimumOrderValue>')
        // Купон с ограничением категорией → скидка на товар с UNAS-ID категории; лимит 0 не отправляется
        ->and($xml)->toMatch('~406A2334CD.*?<BaseType>product</BaseType>.*?<Start>2020.12.11 00:00:00</Start><End>2022.12.12 00:00:00</End>~s')
        ->and($xml)->toContain('<UsableFor><Categories><Category><Id>948439</Id></Category></Categories></UsableFor>')
        ->and(substr_count($xml, '<MaxUsabilityInOrders>'))->toBe(1);
});

test('a coupon that already exists in UNAS is updated with modify', function () {
    $actions = [];

    Http::fake(function (Request $request) use (&$actions) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        preg_match_all('~<Action>(\w+)</Action>~', $request->body(), $matches);
        $actions[] = $matches[1];

        return count($actions) === 1
            ? Http::response('<Coupons><Coupon><Id>406A2334CD</Id><Status>ok</Status></Coupon>'
                .'<Coupon><Id>B8F658156C</Id><Status>error</Status><Error>Coupon already exists</Error></Coupon></Coupons>')
            : Http::response('<Coupons><Coupon><Id>B8F658156C</Id><Status>ok</Status></Coupon></Coupons>');
    });

    expect(app(LegacyCouponMigrationService::class)->migrate())->toBe(['406A2334CD' => null, 'B8F658156C' => null])
        ->and($actions)->toBe([['add', 'add'], ['modify']]);
});
