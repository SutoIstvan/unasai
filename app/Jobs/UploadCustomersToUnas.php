<?php

namespace App\Jobs;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Models\Customer;
use App\Services\UnasCustomerUploadService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Отправляет до 100 покупателей в UNAS одним setCustomer.
 * При исчерпании локального лимита задача откладывается (release) до освобождения окна.
 */
class UploadCustomersToUnas implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    /** Сколько повторных setCustomer максимум делаем для одной пачки (отсев «плохих», переключение add ↔ modify). */
    private const MAX_ATTEMPTS = 12;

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
        // Отправляются как modify по e-mail: уже есть в UNAS, но ID неизвестен
        $modify = [];
        // Получили «не найден» на modify — дальше только add
        $forceAdd = [];
        /** @var array<int, list<string>> $drop поля, отвергнутые UNAS (см. UnasCustomerUploadService::DROP_*) */
        $drop = [];

        // HTTP 400 по одному покупателю ("…HTTP 400: email: причина") — ответ на всю пачку, но UNAS при этом
        // обрабатывает и остальных: корректные покупатели уже созданы. Поэтому после такой ошибки
        // остальных отправляем как modify по e-mail, а виновника помечаем ошибкой (или переключаем add ↔ modify).
        for ($attempt = 0; ; $attempt++) {
            if ($customers->isEmpty()) {
                return;
            }

            try {
                $results = $service->upload($customers, array_keys($modify), $drop);

                break;
            } catch (UnasRateLimitException $exception) {
                $this->release($exception->retryAfter + random_int(5, 60));

                return;
            } catch (UnasApiException $exception) {
                $message = $exception->getMessage();
                $culprit = null;

                if ($attempt < self::MAX_ATTEMPTS && preg_match('~HTTP 4\d\d:\s*(\S+@\S+?):\s~u', $message, $match)) {
                    $email = mb_strtolower(trim($match[1]));
                    $culprit = $customers->first(fn (Customer $customer): bool => $customer->email === $email);
                }

                if ($culprit === null) {
                    $this->markQueued(Customer::UNAS_ERROR, $message);

                    return;
                }

                if (UnasCustomerUploadService::isAlreadyExistsError($message) && ! isset($modify[$culprit->id]) && ! isset($forceAdd[$culprit->id])) {
                    // Пачку уже обработали раньше — все без ID отправляем как modify
                    $modify += $this->withoutUnasId($customers, $forceAdd);

                    continue;
                }

                if (UnasCustomerUploadService::isNotFoundError($message) && isset($modify[$culprit->id])) {
                    unset($modify[$culprit->id]);
                    $forceAdd[$culprit->id] = true;

                    continue;
                }

                // Отвергнутый телефон/адрес — повтор без него (значение уходит в комментарий); остальные уже созданы
                $newDrops = array_diff(UnasCustomerUploadService::droppableFields($message), $drop[$culprit->id] ?? []);

                if ($newDrops !== []) {
                    $drop[$culprit->id] = [...$drop[$culprit->id] ?? [], ...$newDrops];
                    $modify += $this->withoutUnasId($customers->reject(fn (Customer $customer): bool => $customer->is($culprit)), $forceAdd);

                    continue;
                }

                $culprit->forceFill([
                    'unas_status' => Customer::UNAS_ERROR,
                    'unas_error' => mb_substr($message, 0, 2000),
                ])->saveQuietly();
                $customers = $customers->reject(fn (Customer $customer): bool => $customer->is($culprit))->values();
                unset($modify[$culprit->id]);
                // Корректные покупатели этой попытки уже созданы
                $modify += $this->withoutUnasId($customers, $forceAdd);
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

    /**
     * @param  Collection<int, Customer>  $customers
     * @param  array<int, true>  $except
     * @return array<int, true>
     */
    private function withoutUnasId(Collection $customers, array $except): array
    {
        return $customers
            ->filter(fn (Customer $customer): bool => ! $customer->unas_id && ! isset($except[$customer->id]))
            ->mapWithKeys(fn (Customer $customer): array => [$customer->id => true])
            ->all();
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
