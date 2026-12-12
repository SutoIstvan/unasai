<?php

use App\Jobs\UploadOrdersToUnas;
use App\Models\Order;
use App\Services\UnasOrderUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
    ]);
});

function guardOrder(int $legacyId, array $attributes = []): Order
{
    return Order::query()->forceCreate($attributes + [
        'legacy_id' => $legacyId,
        'legacy_status' => 'closed',
        'email' => "o{$legacyId}@example.com",
        'name' => 'Teszt Elek',
        'ordered_at' => now()->subYear(),
        'total_gross' => 1000,
        'items' => [],
        'customer_data' => ['phone' => '0620377'],
        'unas_status' => Order::UNAS_QUEUED,
    ]);
}

test('a batch rejected with HTTP 400 is not split and resent (UNAS may have created part of it)', function () {
    Queue::fake();
    $orders = collect([guardOrder(1), guardOrder(2), guardOrder(3)]);
    $calls = 0;

    Http::fake(function (Request $request) use (&$calls) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        $calls++;

        return Http::response('<Orders><Order><Status>error</Status><Error>add error</Error></Order></Orders>', 400);
    });

    (new UploadOrdersToUnas($orders->pluck("id")->all()))->handle(app(UnasOrderUploadService::class));

    expect($calls)->toBe(1);
    Queue::assertNothingPushed();

    foreach ($orders as $order) {
        expect($order->fresh()->unas_status)->toBe(Order::UNAS_ERROR)
            ->and($order->fresh()->unas_error)->toStartWith(UploadOrdersToUnas::BATCH_REJECTED);
    }
});

test('orders whose previous send has an unknown outcome are not sent again', function () {
    $sent = guardOrder(1, ['unas_error' => UploadOrdersToUnas::SENDING]);
    $calls = 0;

    Http::fake(function () use (&$calls) {
        $calls++;

        return Http::response('<Params><Token>t</Token></Params>');
    });

    (new UploadOrdersToUnas([$sent->id]))->handle(app(UnasOrderUploadService::class));

    expect($calls)->toBe(0)
        ->and($sent->fresh()->unas_status)->toBe(Order::UNAS_ERROR)
        ->and($sent->fresh()->unas_error)->toStartWith(UploadOrdersToUnas::BATCH_REJECTED);
});

test('an invalid order phone is not sent but kept in the admin comment', function () {
    $payload = app(UnasOrderUploadService::class)->payload(guardOrder(5, ['customer_data' => ['phone' => 'binh@azur.hu']]));

    expect($payload['Customer']['Contact']['Phone'])->toBeNull()
        ->and($payload['Comments']['Comment'][0]['Text'])->toContain('Régi telefonszám (nem érvényes): binh@azur.hu');
});

test('audit finds duplicate copies by the legacy order number and adopts keys of unrecorded orders', function () {
    // Отдельный storage: настоящий storage/app/order-audit может использоваться идущей проверкой
    $this->app->useStoragePath(sys_get_temp_dir().'/unas-audit-test-'.uniqid());
    guardOrder(258, ['unas_key' => '118159', 'unas_status' => Order::UNAS_UPLOADED]);
    $pending = guardOrder(300);

    $order = fn (string $key, int $legacyId) => "<Order><Key>59902-{$key}</Key><Date>2018.05.29 17:42:25</Date><DateMod>2026.12.11 17:37:15</DateMod>"
        ."<Customer><Email>o{$legacyId}@example.com</Email></Customer><SumPriceGross>1000</SumPriceGross>"
        ."<Comments><Comment><Type>admin</Type><Text><![CDATA[Régi webshop rendelés #{$legacyId}]]></Text></Comment></Comments></Order>";

    Http::fake(function (Request $request) use ($order) {
        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>t</Token></Params>');
        }

        return Http::response('<Orders>'.$order('100209', 258).$order('118159', 258).$order('120001', 300).$order('120005', 300).'</Orders>');
    });

    $this->artisan('unas:audit-orders', ['--since' => '2026-12-11 16:00', '--adopt' => true])->assertSuccessful();

    $csv = File::get(storage_path('app/order-audit/duplikatumok.csv'));

    expect($pending->fresh()->unas_key)->toBe('120001')
        ->and($pending->fresh()->unas_status)->toBe(Order::UNAS_UPLOADED)
        ->and($csv)->toContain('59902-100209;258')
        ->and($csv)->toContain('59902-120005;300')
        ->and($csv)->not->toMatch('~^59902-118159;~m')
        ->and($csv)->not->toMatch('~^59902-120001;~m');

    File::deleteDirectory(storage_path());
});

test('an expired token triggers one new login and a retry', function () {
    $logins = 0;
    $calls = 0;

    Http::fake(function (Request $request) use (&$logins, &$calls) {
        if (str_ends_with($request->url(), '/login')) {
            $logins++;

            return Http::response("<Params><Token>t{$logins}</Token></Params>");
        }

        $calls++;

        return $request->header('Authorization')[0] === 'Bearer t1'
            ? Http::response('<Error>Authentication Error: expired Token</Error>', 400)
            : Http::response('<Orders></Orders>');
    });

    expect(app(App\Services\UnasApiClient::class)->listOrdersModifiedSince(0, 0))->toBe([])
        ->and($logins)->toBe(2)
        ->and($calls)->toBe(2);
});

test('an order with one invalid address uses the other one and keeps the original in the comment', function () {
    $payload = app(UnasOrderUploadService::class)->payload(guardOrder(6, ['customer_data' => [
        'phone' => '06705508690',
        'billing_zip_code' => '1', 'billing_settlement' => 'Edinburgh', 'billing_address' => 'Fisher Place 9', 'billing_country' => 'Egyesült Királyság',
        'shipping_name' => 'Huszár Antal', 'shipping_zip_code' => '8227', 'shipping_settlement' => 'Felsőörs', 'shipping_address' => 'Mandula sor 19', 'shipping_country' => 'Magyarország',
    ]]));

    expect($payload['Customer']['Addresses']['Invoice'])->toMatchArray(['ZIP' => '8227', 'City' => 'Felsőörs', 'Street' => 'Mandula sor 19'])
        ->and($payload['Customer']['Addresses']['Shipping']['ZIP'])->toBe('8227')
        ->and($payload['Comments']['Comment'][0]['Text'])->toContain('Régi Számlázási cím (hiányos/érvénytelen): 1, Edinburgh, Fisher Place 9');
});
