<?php

namespace App\Jobs;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Models\Customer;
use App\Services\UnasCustomerUploadService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Отправляет до 100 покупателей в UNAS одним setCustomer.
 * При исчерпании локального лимита задача откладывается (release) до освобождения окна.
 */
class UploadCustomersToUnas implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    /** Сколько «плохих» покупателей максимум отсеиваем из одной пачки повторными setCustomer. */
    private const MAX_ISOLATE = 5;

    /**
     * @param  array<int, int>  $customerIds
     */
    public function __construct(public array $customerIds) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(2);
    }

    public function handle(UnasCustomerUploadService $service): void
    {
        $customers = Customer::query()->whereKey($this->customerIds)->get();

        // HTTP 400 по одному покупателю ("…HTTP 400: email: причина") валит всю пачку —
        // такого помечаем ошибкой и отправляем остальных заново.
        for ($attempt = 0; ; $attempt++) {
            if ($customers->isEmpty()) {
                return;
            }

            try {
                $results = $service->upload($customers);

                break;
            } catch (UnasRateLimitException $exception) {
                $this->release($exception->retryAfter + random_int(5, 60));

                return;
            } catch (UnasApiException $exception) {
                $culprit = null;

                if ($attempt < self::MAX_ISOLATE && preg_match('~HTTP 4\d\d:\s*(\S+@\S+?):\s~u', $exception->getMessage(), $match)) {
                    $email = mb_strtolower(trim($match[1]));
                    $culprit = $customers->first(fn (Customer $customer): bool => $customer->email === $email);
                }

                if ($culprit === null) {
                    $this->markQueued(Customer::UNAS_ERROR, $exception->getMessage());

                    return;
                }

                $culprit->forceFill([
                    'unas_status' => Customer::UNAS_ERROR,
                    'unas_error' => mb_substr($exception->getMessage(), 0, 2000),
                ])->saveQuietly();
                $customers = $customers->reject(fn (Customer $customer): bool => $customer->is($culprit))->values();
            }
        }

        foreach ($customers as $customer) {
            $result = $results[$customer->id] ?? ['id' => null, 'status' => 'error', 'error' => 'UNAS не подтвердил загрузку.'];

            if ($result['status'] === 'ok') {
                $customer->forceFill([
                    'unas_id' => $result['id'] ?? $customer->unas_id,
                    'unas_status' => Customer::UNAS_UPLOADED,
                    'unas_error' => $result['error'] ?? null, // напр. предупреждение о баллах
                    'unas_uploaded_at' => now(),
                ])->saveQuietly();

                continue;
            }

            $customer->forceFill([
                'unas_status' => Customer::UNAS_ERROR,
                'unas_error' => mb_substr((string) $result['error'], 0, 2000),
            ])->saveQuietly();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->markQueued(Customer::UNAS_ERROR, (string) $exception?->getMessage());
    }

    private function markQueued(string $status, string $error): void
    {
        Customer::query()
            ->whereKey($this->customerIds)
            ->where('unas_status', Customer::UNAS_QUEUED)
            ->update(['unas_status' => $status, 'unas_error' => mb_substr($error, 0, 2000)]);
    }
}
