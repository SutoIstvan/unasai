<?php

namespace App\Services;

use App\Jobs\SyncLegacyStocksToUnas;
use App\Models\LegacyProduct;
use Illuminate\Support\Collection;

/**
 * Отдельная синхронизация остатков (setStock) по локальным данным, без полной отправки товара.
 *
 * Нужна:
 *  - после импорта истории заказов: каждый setOrder add списывает остаток в UNAS;
 *  - при переключении: финальная синхронизация склада после свежего «Importálás MySQL-ből».
 */
class LegacyStockSyncService
{
    /** Префикс ошибки остатка в unas_error (снимается после успешной синхронизации). */
    public const ERROR_PREFIX = 'Készlet nem frissült: ';

    private const BATCH_SIZE = 50; // пачка из 100 у UNAS уже «массовая» (30 вызовов/час)

    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * @return array{products: int, jobs: int}
     */
    public function dispatch(): array
    {
        $ids = LegacyProduct::query()->whereNotNull('unas_id')->orderBy('id')->pluck('id');
        $chunks = $ids->chunk(self::BATCH_SIZE);

        foreach ($chunks as $chunk) {
            SyncLegacyStocksToUnas::dispatch($chunk->values()->all());
        }

        return ['products' => $ids->count(), 'jobs' => $chunks->count()];
    }

    /**
     * @param  Collection<int, LegacyProduct>  $products
     * @return array<int, ?string> product.id => null (ok) или текст ошибки
     */
    public function sync(Collection $products): array
    {
        $quantities = [];

        foreach ($products as $product) {
            $quantities[$product->sku] = LegacyProductUploadService::stockQuantity($product);
        }

        $responses = $this->client->setStocks($quantities);
        $results = [];

        foreach ($products as $product) {
            $response = $responses[$product->sku] ?? null;
            $results[$product->id] = ($response['status'] ?? 'error') === 'ok'
                ? null
                : ($response['error'] ?? 'UNAS nem adott választ erre a cikkszámra.');
        }

        return $results;
    }
}
