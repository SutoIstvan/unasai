<?php

namespace App\Jobs;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Models\LegacyProduct;
use App\Services\LegacyProductUploadService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Отправляет пачку товаров старого шопа в UNAS (режим full, relations или description).
 * HTTP 4xx из-за одного товара ("…HTTP 400: <Sku>: причина") — этот товар помечается ошибкой,
 * остальные отправляются заново; если виновника не определить — пачка делится пополам.
 */
class UploadLegacyProductsToUnas implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    private const MAX_ISOLATE = 5;

    /** Префикс ошибки режима description (снимается после успешной отправки описания). */
    private const DESCRIPTION_ERROR = 'Leírás: ';

    /**
     * @param  array<int, int>  $productIds
     */
    public function __construct(public array $productIds, public string $mode = LegacyProductUploadService::MODE_FULL) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(2);
    }

    public function handle(LegacyProductUploadService $service): void
    {
        $products = LegacyProduct::query()->whereKey($this->productIds)->orderBy('id')->get();

        for ($attempt = 0; ; $attempt++) {
            if ($products->isEmpty()) {
                return;
            }

            try {
                $results = $service->upload($products, $this->mode);

                break;
            } catch (UnasRateLimitException $exception) {
                $this->release($exception->retryAfter + random_int(5, 60));

                return;
            } catch (UnasApiException $exception) {
                $message = $exception->getMessage();
                $culprit = null;

                if ($attempt < self::MAX_ISOLATE && preg_match('~HTTP 4\d\d:\s*([A-Za-z0-9_-]+):\s~u', $message, $match)) {
                    $culprit = $products->firstWhere('sku', $match[1]);
                }

                if ($culprit !== null) {
                    $this->markError($culprit, $message);
                    $products = $products->reject(fn (LegacyProduct $product): bool => $product->is($culprit))->values();

                    continue;
                }

                if ($products->count() > 1 && preg_match('~HTTP 4\d\d~', $message)) {
                    foreach (array_chunk($products->modelKeys(), (int) ceil($products->count() / 2)) as $half) {
                        self::dispatch($half, $this->mode);
                    }

                    return;
                }

                foreach ($products as $product) {
                    $this->markError($product, $message);
                }

                return;
            }
        }

        foreach ($products as $product) {
            $result = $results[$product->id] ?? ['id' => null, 'status' => 'error', 'error' => 'UNAS не подтвердил загрузку.'];

            if ($result['status'] !== 'ok') {
                $this->markError($product, (string) $result['error']);

                continue;
            }

            $product->forceFill(match ($this->mode) {
                LegacyProductUploadService::MODE_FULL => [
                    'unas_id' => $result['id'] ?? $product->unas_id,
                    'unas_status' => LegacyProduct::UNAS_UPLOADED,
                    'unas_error' => $result['error'] ?? null, // напр. предупреждение об остатке
                    'unas_uploaded_at' => now(),
                    // Если часть картинок не скачалась — хэш не сохраняем, чтобы при следующей отправке повторить
                    'unas_images_hash' => ($result['images_failed'] ?? false)
                        ? null
                        : LegacyProductUploadService::imagesHashFor($product),
                    'unas_description_hash' => $service->descriptionHash($product),
                ],
                LegacyProductUploadService::MODE_DESCRIPTION => [
                    'unas_description_hash' => $service->descriptionHash($product),
                    'unas_error' => str_starts_with((string) $product->unas_error, self::DESCRIPTION_ERROR) ? null : $product->unas_error,
                ],
                default => ['unas_relations_at' => now()],
            })->saveQuietly();
        }
    }

    public function failed(?Throwable $exception): void
    {
        LegacyProduct::query()
            ->whereKey($this->productIds)
            ->where('unas_status', LegacyProduct::UNAS_QUEUED)
            ->update(['unas_status' => LegacyProduct::UNAS_ERROR, 'unas_error' => mb_substr((string) $exception?->getMessage(), 0, 2000)]);
    }

    private function markError(LegacyProduct $product, string $error): void
    {
        $product->forceFill(match ($this->mode) {
            LegacyProductUploadService::MODE_FULL => ['unas_status' => LegacyProduct::UNAS_ERROR, 'unas_error' => mb_substr($error, 0, 2000)],
            LegacyProductUploadService::MODE_DESCRIPTION => ['unas_error' => mb_substr(self::DESCRIPTION_ERROR.$error, 0, 2000)],
            default => ['unas_error' => mb_substr('Kapcsolódó termékek: '.$error, 0, 2000)],
        })->saveQuietly();
    }
}
