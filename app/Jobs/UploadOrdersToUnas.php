<?php

namespace App\Jobs;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Models\Order;
use App\Services\UnasOrderUploadService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Отправляет пачку заказов в UNAS одним setOrder.
 * Если UNAS отклоняет весь запрос (HTTP 4xx из-за одного заказа), пачка делится пополам
 * и отправляется заново — так ошибкой помечается только проблемный заказ.
 */
class UploadOrdersToUnas implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    /**
     * @param  array<int, int>  $orderIds
     */
    public function __construct(public array $orderIds) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(2);
    }

    public function handle(UnasOrderUploadService $service): void
    {
        // Защита от дублей: заказ, уже созданный в UNAS, не отправляем повторно
        $orders = Order::query()->whereKey($this->orderIds)->whereNull('unas_key')->orderBy('ordered_at')->get();

        if ($orders->isEmpty()) {
            return;
        }

        try {
            $results = $service->upload($orders);
        } catch (UnasRateLimitException $exception) {
            $this->release($exception->retryAfter + random_int(5, 60));

            return;
        } catch (UnasApiException $exception) {
            if ($orders->count() > 1 && preg_match('~HTTP 4\d\d~', $exception->getMessage())) {
                foreach (array_chunk($orders->modelKeys(), (int) ceil($orders->count() / 2)) as $half) {
                    self::dispatch($half);
                }

                return;
            }

            $this->markQueued($exception->getMessage());

            return;
        }

        foreach ($orders as $order) {
            $result = $results[$order->id] ?? ['key' => null, 'status' => 'error', 'error' => 'UNAS не подтвердил загрузку.'];

            $order->forceFill($result['status'] === 'ok'
                ? [
                    'unas_key' => $result['key'],
                    'unas_status' => Order::UNAS_UPLOADED,
                    'unas_error' => null,
                    'unas_uploaded_at' => now(),
                ]
                : [
                    'unas_status' => Order::UNAS_ERROR,
                    'unas_error' => mb_substr((string) $result['error'], 0, 2000),
                ])->saveQuietly();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->markQueued((string) $exception?->getMessage());
    }

    private function markQueued(string $error): void
    {
        Order::query()
            ->whereKey($this->orderIds)
            ->where('unas_status', Order::UNAS_QUEUED)
            ->update(['unas_status' => Order::UNAS_ERROR, 'unas_error' => mb_substr($error, 0, 2000)]);
    }
}
