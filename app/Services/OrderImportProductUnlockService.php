<?php

namespace App\Services;

use App\Models\LegacyProduct;
use App\Models\Order;
use Illuminate\Support\Collection;

/**
 * Временное «открытие» товаров для импорта истории заказов.
 *
 * UNAS не создаёт заказ (setOrder add → «HTTP 400: add error»), если в нём есть товар в статусе
 * 0 (неактивен) или 3 (нельзя купить). Удалённые товары (артикула нет в UNAS) не мешают:
 * строка сохраняется как свободная позиция.
 *
 * Порядок: unlock() → загрузка заказов → relock(). relock() сначала выставляет остаток (setStock),
 * потому что UNAS не даёт вернуть «нельзя купить при нулевом остатке», пока остаток отрицательный
 * (а импорт заказов остаток списывает).
 */
class OrderImportProductUnlockService
{
    private const BATCH_SIZE = 50; // пачка из 100 у UNAS уже «массовая» (30 вызовов/час)

    public function __construct(
        private readonly UnasApiClient $client,
        private readonly LegacyProductUploadService $products,
    ) {}

    /**
     * Загруженные в UNAS, но не покупаемые товары, которые встречаются в ожидающих заказах
     * и ещё не открыты.
     *
     * @return Collection<int, LegacyProduct>
     */
    public function blockingProducts(): Collection
    {
        $skus = $this->pendingOrderSkus();

        return LegacyProduct::query()
            ->whereNotNull('unas_id')
            ->whereNull('unas_order_unlocked_at')
            ->where(fn ($q) => $q->where('published', false)->orWhere('available', false)->orWhere('price_gross', '<=', 0))
            ->orderBy('id')
            ->get()
            ->filter(fn (LegacyProduct $product): bool => isset($skus[$product->sku])
                || ($product->sku_original !== null && isset($skus[$product->sku_original])))
            ->values();
    }

    /** Сколько ожидающих заказов содержат хотя бы один из товаров. */
    public function blockedOrdersCount(Collection $products): int
    {
        $skus = [];

        foreach ($products as $product) {
            $skus[$product->sku] = true;

            if ($product->sku_original !== null) {
                $skus[$product->sku_original] = true;
            }
        }

        if ($skus === []) {
            return 0;
        }

        $count = 0;

        foreach (Order::pendingUpload()->select(['id', 'items'])->lazyById(1000) as $order) {
            foreach ($order->items ?? [] as $item) {
                if (($item['type'] ?? null) === 'product' && isset($skus[(string) $item['sku']])) {
                    $count++;

                    break;
                }
            }
        }

        return $count;
    }

    public function unlockedCount(): int
    {
        return LegacyProduct::query()->whereNotNull('unas_order_unlocked_at')->count();
    }

    /**
     * Делает товары покупаемыми: статус 1, покупка при нулевом остатке разрешена.
     * Прогресс сохраняется по пачкам — при UnasRateLimitException можно просто запустить ещё раз.
     *
     * @return array{unlocked: int, errors: array<string, string>} errors: sku => текст
     */
    public function unlock(): array
    {
        $unlocked = 0;
        $errors = [];

        foreach ($this->blockingProducts()->chunk(self::BATCH_SIZE) as $chunk) {
            $chunk = $chunk->values();
            $results = $this->client->setProductsTree($chunk->map(fn (LegacyProduct $product): array => [
                'Action' => 'modify',
                'Sku' => $product->sku,
                'Statuses' => ['Status' => [['Type' => 'base', 'Value' => 1]]],
                'Stocks' => ['Status' => ['Active' => '1', 'Empty' => '1']],
            ])->all());

            foreach ($chunk as $index => $product) {
                if (($results[$index]['status'] ?? 'error') === 'ok') {
                    $product->forceFill(['unas_order_unlocked_at' => now()])->saveQuietly();
                    $unlocked++;
                } else {
                    $errors[$product->sku] = (string) ($results[$index]['error'] ?? 'nincs válasz');
                }
            }
        }

        return ['unlocked' => $unlocked, 'errors' => $errors];
    }

    /**
     * Возвращает открытым товарам остаток и обычный статус.
     *
     * @return array{relocked: int, errors: array<string, string>} errors: sku => текст
     */
    public function relock(): array
    {
        $relocked = 0;
        $errors = [];
        $products = LegacyProduct::query()->whereNotNull('unas_order_unlocked_at')->with('stickers')->orderBy('id')->get();

        foreach ($products->chunk(self::BATCH_SIZE) as $chunk) {
            $chunk = $chunk->values();

            $stocks = $this->client->setStocks($chunk->mapWithKeys(fn (LegacyProduct $product): array => [
                $product->sku => LegacyProductUploadService::stockQuantity($product),
            ])->all());

            $results = $this->client->setProductsTree($chunk->map(fn (LegacyProduct $product): array => [
                'Action' => 'modify',
                'Sku' => $product->sku,
            ] + $this->products->availabilityNodes($product))->all());

            foreach ($chunk as $index => $product) {
                if (($results[$index]['status'] ?? 'error') === 'ok') {
                    $product->forceFill(['unas_order_unlocked_at' => null])->saveQuietly();
                    $relocked++;

                    continue;
                }

                $stockError = ($stocks[$product->sku]['status'] ?? 'error') !== 'ok'
                    ? ' (készlet: '.($stocks[$product->sku]['error'] ?? 'nincs válasz').')'
                    : '';
                $errors[$product->sku] = ($results[$index]['error'] ?? 'nincs válasz').$stockError;
            }
        }

        return ['relocked' => $relocked, 'errors' => $errors];
    }

    /**
     * Артикулы товарных строк ожидающих заказов (как в заказе: исходный или исправленный).
     *
     * @return array<string, true>
     */
    private function pendingOrderSkus(): array
    {
        $skus = [];

        foreach (Order::pendingUpload()->select(['id', 'items'])->lazyById(1000) as $order) {
            foreach ($order->items ?? [] as $item) {
                if (($item['type'] ?? null) === 'product' && ($item['sku'] ?? null) !== null) {
                    $skus[(string) $item['sku']] = true;
                }
            }
        }

        return $skus;
    }
}
