<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Кэш "артикул => ID" всех товаров UNAS. Загружается одним getProduct (minimal) на прогон,
 * вместо getProduct с 100+ артикулами в каждой пачке (у UNAS очень жёсткий лимит на такие запросы).
 * ID = 0 означает "товар есть, ID неизвестен" (только что создан нами через add).
 */
class UnasRemoteProductIndex
{
    private const KEY = 'unas-remote-product-index';

    private const TTL_HOURS = 12;

    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * @return array<string, int>
     */
    public function all(): array
    {
        $cached = Cache::get(self::KEY);

        if (is_array($cached)) {
            return $cached;
        }

        // Несколько воркеров не должны одновременно скачивать индекс
        return Cache::lock(self::KEY.':fetch', 900)->block(900, function (): array {
            $cached = Cache::get(self::KEY);

            if (is_array($cached)) {
                return $cached;
            }

            $index = $this->client->listAllProducts();
            Cache::put(self::KEY, $index, now()->addHours(self::TTL_HOURS));

            return $index;
        });
    }

    /**
     * @param  array<int, string>  $skus
     * @return array<string, int> только найденные артикулы
     */
    public function find(array $skus): array
    {
        return array_intersect_key($this->all(), array_flip($skus));
    }

    /**
     * Отмечает артикулы как существующие в UNAS (после успешного add).
     *
     * @param  array<int, string>  $skus
     */
    public function remember(array $skus): void
    {
        if ($skus === []) {
            return;
        }

        Cache::lock(self::KEY.':fetch', 30)->block(30, function () use ($skus): void {
            $cached = Cache::get(self::KEY);

            if (! is_array($cached)) {
                return; // индекса нет — при следующем all() он загрузится целиком
            }

            foreach ($skus as $sku) {
                $cached[$sku] ??= 0;
            }

            Cache::put(self::KEY, $cached, now()->addHours(self::TTL_HOURS));
        });
    }

    public function forget(): void
    {
        Cache::forget(self::KEY);
    }
}
