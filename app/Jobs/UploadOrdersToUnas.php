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
 * Если UNAS отклоняет весь запрос (HTTP 4xx из-за одного заказа), вся пачка помечается ошибкой BATCH_REJECTED:
 * повторная отправка создала бы дубли (UNAS создаёт корректные заказы даже при 400).
 *
 * ВАЖНО: с очередью database на SQLite запускать только ОДИН воркер — иначе одну задачу могут взять
 * два воркера одновременно (дубли заказов).
 */
class UploadOrdersToUnas implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    /** Пачка отклонена целиком: часть заказов могла создаться — сначала unas:audit-orders --adopt. */
    /** Метка «запрос отправлен, ответ ещё не сохранён» (в unas_error при статусе queued). */
    public const SENDING = '…küldés folyamatban';

    public const BATCH_REJECTED ='Csomag elutasítva (lehet, hogy részben létrejött — unas:audit-orders --adopt): ';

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

        // Предыдущая попытка отправила пачку, но не дождалась/не сохранила ответ (сон ПК, таймаут, падение воркера):
        // повтор создал бы дубли — помечаем для проверки через unas:audit-orders --adopt
        $unknown = $orders->filter(fn (Order $order): bool => $order->unas_error === self::SENDING);

        if ($unknown->isNotEmpty()) {
            Order::query()->whereKey($unknown->modelKeys())->update([
                'unas_status' => Order::UNAS_ERROR,
                'unas_error' => self::BATCH_REJECTED.'előző küldés eredménye ismeretlen',
            ]);
            $orders = $orders->diff($unknown);

            if ($orders->isEmpty()) {
                return;
            }
        }

        Order::query()->whereKey($orders->modelKeys())->update(['unas_error' => self::SENDING]);

        try {
            $results = $service->upload($orders);
        } catch (UnasRateLimitException $exception) {
            // Лимит срабатывает до отправки — запрос не ушёл
            Order::query()->whereKey($orders->modelKeys())->update(['unas_error' => null]);
            $this->release($exception->retryAfter + random_int(5, 60));

            return;
        } catch (UnasApiException $exception) {
            // НЕ делим пачку и НЕ отправляем повторно: на HTTP 400 «add error» UNAS всё равно создаёт
            // корректные заказы пачки (проверено 2026-12-11 — повторная отправка дала ~6 500 дублей).
            // Созданные находит и привязывает `php artisan unas:audit-orders --adopt`, остальные — повтор по одному.
            $message = $orders->count() > 1 && preg_match('~HTTP 4\d\d~', $exception->getMessage())
                ? self::BATCH_REJECTED.$exception->getMessage()
                : $exception->getMessage();

            $this->markQueued($message);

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
