<?php

namespace App\Services;

use App\Jobs\UploadProductsToUnas;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

class UnasProductQueue
{
    public function __construct(private readonly UnasRemoteProductIndex $remoteIndex) {}

    /**
     * Ставит товары в очередь пачками по product_batch_size (<100: пачку из 100 UNAS уже считает «массовой», лимит 30/час).
     *
     * @param  Builder<Product>|array<int, int>  $products
     * @return array{products: int, jobs: int, estimated_minutes: int}
     */
    public function dispatch(Builder|array $products): array
    {
        $query = $products instanceof Builder ? $products : Product::query()->whereKey($products);
        $batchSize = min(99, max(1, (int) config('services.unas.product_batch_size', 50)));

        $ids = (clone $query)->orderBy('id')->pluck('id');

        if ($ids->isEmpty()) {
            return ['products' => 0, 'jobs' => 0, 'estimated_minutes' => 0];
        }

        // Если товар уже в очереди, повторно не ставим
        $alreadyQueued = Product::query()->whereKey($ids)->where('unas_status', Product::UNAS_QUEUED)->pluck('id')->flip();
        $ids = $ids->reject(fn (int $id): bool => $alreadyQueued->has($id))->values();

        if ($ids->isEmpty()) {
            return ['products' => 0, 'jobs' => 0, 'estimated_minutes' => 0];
        }

        // Новый прогон начинаем со свежего списка товаров UNAS (1 вызов getProduct на весь прогон)
        $this->remoteIndex->forget();

        foreach ($ids->chunk(1000) as $chunk) {
            Product::query()->whereKey($chunk)->update(['unas_status' => Product::UNAS_QUEUED, 'unas_error' => null]);
        }

        $chunks = $ids->chunk($batchSize);

        foreach ($chunks as $chunk) {
            UploadProductsToUnas::dispatch($chunk->values()->all());
        }

        return [
            'products' => $ids->count(),
            'jobs' => $chunks->count(),
            'estimated_minutes' => $this->estimateMinutes($chunks->count()),
        ];
    }

    /**
     * Пачки больше не делают getProduct (индекс грузится один раз), поэтому время упирается
     * в обработку setProduct на стороне UNAS (импорт картинок) — ориентировочно ~1 мин на пачку.
     */
    public function estimateMinutes(int $jobs): int
    {
        return max(1, $jobs);
    }
}
