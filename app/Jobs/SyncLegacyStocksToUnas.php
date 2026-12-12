<?php

namespace App\Jobs;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Models\LegacyProduct;
use App\Services\LegacyStockSyncService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Отправляет остатки до 100 товаров одним setStock. Статус загрузки товара не меняет:
 * проблема пишется в unas_error с префиксом LegacyStockSyncService::ERROR_PREFIX.
 */
class SyncLegacyStocksToUnas implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    /**
     * @param  array<int, int>  $productIds
     */
    public function __construct(public array $productIds) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(2);
    }

    public function handle(LegacyStockSyncService $service): void
    {
        $products = LegacyProduct::query()->whereKey($this->productIds)->whereNotNull('unas_id')->get();

        if ($products->isEmpty()) {
            return;
        }

        try {
            $results = $service->sync($products);
        } catch (UnasRateLimitException $exception) {
            $this->release($exception->retryAfter + random_int(5, 60));

            return;
        } catch (UnasApiException $exception) {
            $results = $products->mapWithKeys(fn (LegacyProduct $product): array => [$product->id => $exception->getMessage()])->all();
        }

        foreach ($products as $product) {
            $error = $results[$product->id] ?? null;
            $hadStockError = str_starts_with((string) $product->unas_error, LegacyStockSyncService::ERROR_PREFIX);

            if ($error !== null) {
                $product->forceFill(['unas_error' => mb_substr(LegacyStockSyncService::ERROR_PREFIX.$error, 0, 2000)])->saveQuietly();
            } elseif ($hadStockError) {
                $product->forceFill(['unas_error' => null])->saveQuietly();
            }
        }
    }
}
