<?php

use App\Jobs\SyncLegacyStocksToUnas;
use App\Models\LegacyProduct;
use App\Models\Order;
use App\Services\OrderImportProductUnlockService;
use App\Services\UnasOrderUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'services.unas.api_key' => 'test-api-key',
        'services.unas.base_url' => 'https://api.unas.eu/shop/',
    ]);
});

function importToolsProduct(string $sku, array $attributes = []): LegacyProduct
{
    static $id = 0;
    $id++;

    return LegacyProduct::query()->create($attributes + [
        'legacy_id' => $id,
        'legacy_version_id' => $id,
        'sku' => $sku,
        'name' => "Product {$sku}",
        'price_gross' => 1000,
        'unas_id' => 1000 + $id,
    ]);
}

function importToolsOrder(int $legacyId, array $skus, array $attributes = []): Order
{
    return Order::query()->create($attributes + [
        'legacy_id' => $legacyId,
        'legacy_status' => 'completed',
        'items' => array_map(fn (string $sku): array => ['sku' => $sku, 'name' => $sku, 'qty' => 1, 'price_gross' => 1000, 'type' => 'product'], $skus),
        'customer_data' => [],
    ]);
}

/**
 * Фейковый UNAS: отвечает ok на каждый Sku из запроса и записывает запросы.
 *
 * @param  array<int, string>  $failSkus
 */
function importToolsFakeUnas(array &$requests, array $failSkus = []): void
{
    Http::fake(function (Request $request) use (&$requests, $failSkus) {
        $requests[] = $request;

        if (str_ends_with($request->url(), '/login')) {
            return Http::response('<Params><Token>test-token</Token></Params>');
        }

        preg_match_all('~<Sku>([^<]+)</Sku>~', $request->body(), $matches);
        $items = implode('', array_map(
            fn (string $sku): string => "<Product><Sku>{$sku}</Sku>"
                .(in_array($sku, $failSkus, true) ? '<Status>error</Status><Error>bad stock</Error>' : '<Status>ok</Status>')
                .'</Product>',
            $matches[1],
        ));

        return Http::response("<Products>{$items}</Products>");
    });
}

test('finds only unbuyable uploaded products used in pending orders', function () {
    importToolsProduct('BUYABLE');
    importToolsProduct('UNAVAILABLE', ['available' => false]);
    importToolsProduct('UNPUBLISHED', ['published' => false]);
    importToolsProduct('ZERO-PRICE', ['price_gross' => 0]);
    importToolsProduct('FIXED-SKU', ['available' => false, 'sku_original' => 'FIXED SKU']);
    importToolsProduct('NOT-IN-UNAS', ['available' => false, 'unas_id' => null]);
    importToolsProduct('ONLY-UPLOADED-ORDER', ['available' => false]);
    importToolsProduct('ONLY-UNFINISHED-ORDER', ['available' => false]);

    importToolsOrder(1, ['BUYABLE', 'UNAVAILABLE', 'UNPUBLISHED', 'ZERO-PRICE']);
    importToolsOrder(2, ['FIXED SKU', 'NOT-IN-UNAS', 'DELETED-PRODUCT']);
    importToolsOrder(3, ['ONLY-UPLOADED-ORDER'], ['unas_key' => '100001', 'unas_status' => Order::UNAS_UPLOADED]);
    importToolsOrder(4, ['ONLY-UNFINISHED-ORDER'], ['legacy_status' => 'unfinished']);
    importToolsOrder(5, ['BUYABLE']);

    $service = app(OrderImportProductUnlockService::class);
    $blocking = $service->blockingProducts();

    expect($blocking->pluck('sku')->all())->toBe(['UNAVAILABLE', 'UNPUBLISHED', 'ZERO-PRICE', 'FIXED-SKU'])
        ->and($service->blockedOrdersCount($blocking))->toBe(2);
});

test('unlock makes blocking products buyable and remembers them', function () {
    importToolsProduct('UNAVAILABLE', ['available' => false]);
    importToolsProduct('UNPUBLISHED', ['published' => false]);
    importToolsOrder(1, ['UNAVAILABLE', 'UNPUBLISHED']);

    $requests = [];
    importToolsFakeUnas($requests, failSkus: ['UNPUBLISHED']);

    $result = app(OrderImportProductUnlockService::class)->unlock();

    $setProduct = collect($requests)->first(fn (Request $request): bool => str_ends_with($request->url(), '/setProduct'));

    expect($result['unlocked'])->toBe(1)
        ->and($result['errors'])->toHaveKey('UNPUBLISHED')
        ->and(LegacyProduct::query()->where('sku', 'UNAVAILABLE')->value('unas_order_unlocked_at'))->not->toBeNull()
        ->and(LegacyProduct::query()->where('sku', 'UNPUBLISHED')->value('unas_order_unlocked_at'))->toBeNull()
        ->and($setProduct->body())->toContain('<Action>modify</Action>')
        ->and($setProduct->body())->toContain('<Value>1</Value>')
        ->and($setProduct->body())->toContain('<Empty>1</Empty>');

    // Повторный запуск не трогает уже открытые товары
    expect(app(OrderImportProductUnlockService::class)->blockingProducts()->pluck('sku')->all())->toBe(['UNPUBLISHED']);
});

test('relock restores stock first, then the original status and empty-stock rule', function () {
    importToolsProduct('UNAVAILABLE', ['available' => false, 'stock' => -3, 'unas_order_unlocked_at' => now()]);
    importToolsProduct('UNPUBLISHED', ['published' => false, 'stock' => 7, 'unas_order_unlocked_at' => now()]);
    importToolsProduct('UNTOUCHED', ['available' => false]);

    $requests = [];
    importToolsFakeUnas($requests);

    $result = app(OrderImportProductUnlockService::class)->relock();

    $endpoints = collect($requests)->map(fn (Request $request): string => basename($request->url()))->reject('login')->values()->all();
    $setStock = collect($requests)->first(fn (Request $request): bool => str_ends_with($request->url(), '/setStock'));
    $setProduct = collect($requests)->first(fn (Request $request): bool => str_ends_with($request->url(), '/setProduct'));

    expect($result['relocked'])->toBe(2)
        ->and($endpoints)->toBe(['setStock', 'setProduct'])
        ->and($setStock->body())->toContain('<Sku>UNAVAILABLE</Sku><Stocks><Stock><Qty>0</Qty>')
        ->and($setStock->body())->toContain('<Sku>UNPUBLISHED</Sku><Stocks><Stock><Qty>7</Qty>')
        ->and($setStock->body())->not->toContain('UNTOUCHED')
        ->and($setProduct->body())->toContain('<Sku>UNAVAILABLE</Sku><Statuses><Status><Type>base</Type><Value>3</Value></Status></Statuses><Stocks><Status><Active>1</Active><Empty>0</Empty>')
        ->and($setProduct->body())->toContain('<Sku>UNPUBLISHED</Sku><Statuses><Status><Type>base</Type><Value>0</Value></Status></Statuses><Stocks><Status><Active>1</Active><Empty>1</Empty>')
        ->and(LegacyProduct::query()->whereNotNull('unas_order_unlocked_at')->count())->toBe(0);
});

test('stock sync sends local stock and records per-product stock errors', function () {
    $ok = importToolsProduct('OK-SKU', ['stock' => 4, 'unas_error' => 'Készlet nem frissült: old problem']);
    $bad = importToolsProduct('BAD-SKU', ['stock' => 2]);
    $other = importToolsProduct('OTHER-ERROR', ['stock' => 1, 'unas_error' => 'Kép hiba']);

    $requests = [];
    importToolsFakeUnas($requests, failSkus: ['BAD-SKU']);

    SyncLegacyStocksToUnas::dispatchSync([$ok->id, $bad->id, $other->id]);

    expect($ok->fresh()->unas_error)->toBeNull()
        ->and($bad->fresh()->unas_error)->toBe('Készlet nem frissült: bad stock')
        ->and($other->fresh()->unas_error)->toBe('Kép hiba');
});

test('order payload keeps the legacy order number and admin note in one admin comment', function () {
    $order = importToolsOrder(26189, ['SKU-1'], ['admin_note' => 'Késve érkezett.', 'user_note' => 'Kérem hívjon.']);

    $comments = app(UnasOrderUploadService::class)->payload($order)['Comments']['Comment'];

    expect($comments)->toBe([
        ['Type' => 'admin', 'Text' => "Régi webshop rendelés #26189\n\nKésve érkezett."],
        ['Type' => 'customer', 'Text' => 'Kérem hívjon.'],
    ]);
});
