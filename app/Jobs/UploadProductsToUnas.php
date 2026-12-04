<?php

namespace App\Jobs;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Models\Product;
use App\Services\UnasProductUploadService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Отправляет до 100 товаров в UNAS одним setProduct.
 * При исчерпании локального лимита задача откладывается (release) до освобождения окна.
 */
class UploadProductsToUnas implements ShouldQueue
{
    use Queueable;

    // retry_after очереди (DB_QUEUE_RETRY_AFTER) должен быть больше этого значения
    public int $timeout = 900;

    /** Сколько «плохих» товаров максимум отсеиваем из одной пачки повторными setProduct. */
    private const MAX_ISOLATE = 5;

    /**
     * @param  array<int, int>  $productIds
     */
    public function __construct(public array $productIds) {}

    /** Повторы по лимитам ограничены временем, а не числом попыток. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(2);
    }

    public function handle(UnasProductUploadService $service): void
    {
        $products = Product::query()->whereKey($this->productIds)->get();

        // UNAS отклоняет весь setProduct из-за одного товара ("HTTP 400: <Sku>: Filename: …").
        // Такой товар помечаем ошибкой и отправляем остальные заново (не больше MAX_ISOLATE раз).
        for ($attempt = 0; ; $attempt++) {
            if ($products->isEmpty()) {
                return;
            }

            try {
                $result = $service->upload($products);

                break;
            } catch (UnasRateLimitException $exception) {
                // Запрос не отправлялся — просто ждём освобождения лимита (+ разброс, чтобы задачи не стартовали разом)
                $this->release($exception->retryAfter + random_int(5, 60));

                return;
            } catch (UnasApiException $exception) {
                $culprit = $attempt < self::MAX_ISOLATE ? $this->culprit($products, $exception->getMessage()) : null;

                if ($culprit === null) {
                    $this->markAll(Product::UNAS_ERROR, $exception->getMessage());

                    return;
                }

                $culprit->forceFill([
                    'unas_status' => Product::UNAS_ERROR,
                    'unas_error' => mb_substr($exception->getMessage(), 0, 2000),
                ])->saveQuietly();
                $products = $products->reject(fn (Product $product): bool => $product->is($culprit))->values();
            }
        }

        $uploaded = array_fill_keys($result['uploaded_skus'], true);

        foreach ($products as $product) {
            $sku = trim((string) $product->cikkszam);
            $warnings = array_values(array_filter(
                $result['warnings'],
                fn (string $warning): bool => str_starts_with($warning, "{$sku}:"),
            ));

            if (isset($uploaded[$sku])) {
                $product->forceFill([
                    'unas_status' => Product::UNAS_UPLOADED,
                    'unas_error' => $warnings === [] ? null : mb_substr(implode("\n", $warnings), 0, 2000),
                    'unas_uploaded_at' => now(),
                    'unas_images_hash' => $result['image_hashes'][$sku] ?? $product->unas_images_hash,
                ])->saveQuietly();

                continue;
            }

            $product->forceFill([
                'unas_status' => Product::UNAS_ERROR,
                'unas_error' => mb_substr($result['sku_errors'][$sku] ?? 'UNAS не подтвердил загрузку.', 0, 2000),
            ])->saveQuietly();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->markAll(Product::UNAS_ERROR, (string) $exception?->getMessage());
    }

    /**
     * Товар пачки, на который указывает ошибка UNAS вида "…HTTP 400: <Sku>: причина".
     *
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     */
    private function culprit(\Illuminate\Support\Collection $products, string $message): ?Product
    {
        if (! preg_match('~HTTP 4\d\d:\s*(.+?):\s~u', $message, $match)) {
            return null;
        }

        $sku = trim($match[1]);

        return $products->first(fn (Product $product): bool => trim((string) $product->cikkszam) === $sku);
    }

    private function markAll(string $status, string $error): void
    {
        Product::query()
            ->whereKey($this->productIds)
            ->where('unas_status', Product::UNAS_QUEUED)
            ->update(['unas_status' => $status, 'unas_error' => mb_substr($error, 0, 2000)]);
    }
}
