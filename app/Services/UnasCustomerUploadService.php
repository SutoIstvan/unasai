<?php

namespace App\Services;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Jobs\UploadCustomersToUnas;
use App\Models\Customer;
use App\Support\LegacyWebshop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Отправка покупателей в UNAS (setCustomer).
 *
 * Пароли НЕ переносятся: в старой базе они SHA1, а UNAS принимает только bcrypt (PasswordCrypted).
 * Покупатели входят через «Elfelejtett jelszó» и задают новый пароль.
 */
class UnasCustomerUploadService
{
    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * @param  Builder<Customer>|array<int, int>  $customers
     * @return array{customers: int, jobs: int}
     */
    public function dispatch(Builder|array $customers): array
    {
        $query = $customers instanceof Builder ? $customers : Customer::query()->whereKey($customers);
        $ids = (clone $query)
            ->where(fn (Builder $q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', Customer::UNAS_QUEUED))
            ->orderBy('id')
            ->pluck('id');

        if ($ids->isEmpty()) {
            return ['customers' => 0, 'jobs' => 0];
        }

        foreach ($ids->chunk(1000) as $chunk) {
            Customer::query()->whereKey($chunk)->update(['unas_status' => Customer::UNAS_QUEUED, 'unas_error' => null]);
        }

        $chunks = $ids->chunk(min(100, max(1, (int) config('services.unas.customer_batch_size', 100))));

        foreach ($chunks as $chunk) {
            UploadCustomersToUnas::dispatch($chunk->values()->all());
        }

        return ['customers' => $ids->count(), 'jobs' => $chunks->count()];
    }

    /**
     * Отправляет пачку. Новые — action=add; если UNAS ответит, что email уже есть, — повтор как modify по email.
     *
     * @param  Collection<int, Customer>  $customers
     * @return array<int, array{id: ?int, status: string, error: ?string}> customer.id => результат
     */
    public function upload(Collection $customers): array
    {
        $customers = $customers->values();
        $payload = $customers->map(fn (Customer $customer): array => $this->payload(
            $customer,
            $customer->unas_id ? 'modify' : 'add',
        ))->all();

        $results = [];
        $retry = [];

        foreach ($this->client->setCustomers($payload) as $index => $result) {
            $customer = $customers[$index];

            if ($result['status'] !== 'ok' && ! $customer->unas_id && $this->isAlreadyExists((string) $result['error'])) {
                $retry[] = $customer;

                continue;
            }

            $results[$customer->id] = $result;
        }

        if ($retry !== []) {
            $retry = collect($retry);
            $payload = $retry->map(fn (Customer $customer): array => $this->payload($customer, 'modify'))->all();

            foreach ($this->client->setCustomers($payload) as $index => $result) {
                $results[$retry[$index]->id] = $result;
            }
        }

        $this->setPointsForCreated($customers, $results);

        return $results;
    }

    /**
     * При action=add UNAS игнорирует PointsAccount/Balance (проверено: баланс 0), а при modify — записывает.
     * Поэтому новым покупателям с баллами выставляем баланс отдельным setCustomer (один запрос на пачку).
     *
     * @param  Collection<int, Customer>  $customers
     * @param  array<int, array{id: ?int, status: string, error: ?string}>  $results
     */
    private function setPointsForCreated(Collection $customers, array &$results): void
    {
        $targets = $customers->filter(fn (Customer $customer): bool => ! $customer->unas_id
            && $customer->reward > 0
            && ($results[$customer->id]['status'] ?? null) === 'ok'
            && ($results[$customer->id]['id'] ?? null) !== null)->values();

        if ($targets->isEmpty()) {
            return;
        }

        $payload = $targets->map(fn (Customer $customer): array => [
            'Action' => 'modify',
            'Id' => $results[$customer->id]['id'],
            'Email' => $customer->email,
            'PointsAccount' => ['Balance' => (int) $customer->reward],
        ])->all();

        try {
            $pointResults = $this->client->setCustomers($payload);
        } catch (UnasRateLimitException $exception) {
            // Задача повторится целиком: add → «уже есть» → modify по email (с баллами)
            throw $exception;
        } catch (UnasApiException $exception) {
            // Покупатели уже созданы — не теряем их ID, только помечаем проблему с баллами
            foreach ($targets as $customer) {
                $results[$customer->id]['error'] = 'Pontok beállítása sikertelen: '.$exception->getMessage();
            }

            return;
        }

        foreach ($targets as $index => $customer) {
            if (($pointResults[$index]['status'] ?? 'error') !== 'ok') {
                $results[$customer->id]['error'] = 'Pontok beállítása sikertelen: '.($pointResults[$index]['error'] ?? '');
            }
        }
    }

    /**
     * Дерево XML-тегов setCustomer для одного покупателя.
     *
     * @return array<string, mixed>
     */
    public function payload(Customer $customer, string $action): array
    {
        $isCompany = $customer->company_name !== null;

        $node = [
            'Action' => $action,
            'Id' => $action === 'modify' ? $customer->unas_id : null,
            'Email' => $customer->email,
            'Contact' => [
                'Name' => $customer->name ?? $customer->billing_name,
                'Phone' => $customer->phone,
                'Mobile' => $customer->mobile,
                'Lang' => 'hu',
            ],
            'Addresses' => [
                'Invoice' => self::withTax(self::addressNode(
                    $isCompany ? $customer->company_name : $customer->billing_name,
                    $customer->billing_zip,
                    $customer->billing_city,
                    $customer->billing_street,
                    $customer->billing_country,
                ), $customer->tax_number, $isCompany),
                'Shipping' => self::addressNode(
                    $customer->shipping_name,
                    $customer->shipping_zip,
                    $customer->shipping_city,
                    $customer->shipping_street,
                    $customer->shipping_country,
                ),
            ],
            'Authorize' => [
                'Customer' => 'yes',
                'Admin' => $customer->active ? 'yes' : 'no',
            ],
            'Newsletter' => [
                'Subscribed' => $customer->newsletter ? 'yes' : 'no',
                'Authorized' => $customer->newsletter ? 'yes' : 'no',
            ],
            'PointsAccount' => [
                'Balance' => (int) $customer->reward,
            ],
            'Comment' => $customer->admin_note,
        ];

        if ((float) $customer->discount > 0) {
            $node['Discount'] = ['Total' => (float) $customer->discount];
        }

        // Дату регистрации UNAS принимает только при создании
        if ($action === 'add' && $customer->registered_at !== null) {
            $node['Dates'] = ['Registration' => $customer->registered_at->format('Y.m.d H:i:s')];
        }

        return $node;
    }

    /**
     * Добавляет налоговый номер и тип покупателя к адресу для счёта (если адрес вообще отправляется).
     *
     * @param  array<string, string>  $address
     * @return array<string, string>
     */
    public static function withTax(array $address, ?string $taxNumber, bool $isCompany = false): array
    {
        if ($address === []) {
            return [];
        }

        return $address + array_filter([
            'TaxNumber' => $taxNumber,
            'CustomerType' => $isCompany || $taxNumber ? 'company' : 'private',
        ]);
    }

    /**
     * Узел адреса для setCustomer / setOrder.
     * UNAS отклоняет неполный адрес ("Empty billing address street"), поэтому без индекса, города
     * или улицы адрес не отправляем вовсе (пустой массив → тег не создаётся).
     *
     * @return array<string, string>
     */
    public static function addressNode(?string $name, ?string $zip, ?string $city, ?string $street, ?string $country): array
    {
        if ($zip === null || $city === null || $street === null || $zip === '' || $city === '' || $street === '') {
            return [];
        }

        return array_filter([
            'Name' => $name,
            'ZIP' => $zip,
            'City' => $city,
            'Street' => $street,
            'Country' => $country,
            'CountryCode' => LegacyWebshop::countryCode($country),
        ], fn (?string $value): bool => $value !== null && $value !== '');
    }

    private function isAlreadyExists(string $error): bool
    {
        return (bool) preg_match('~already|exist|létezik|foglalt|használatban~iu', $error);
    }
}
