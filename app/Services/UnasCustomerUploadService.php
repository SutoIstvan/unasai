<?php

namespace App\Services;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Jobs\UploadCustomersToUnas;
use App\Models\Customer;
use App\Models\Order;
use App\Support\LegacyWebshop;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Отправка покупателей в UNAS (setCustomer).
 *
 * Пароли НЕ переносятся: в старой базе они SHA1, а UNAS принимает только bcrypt (PasswordCrypted).
 * Покупатели входят через «Elfelejtett jelszó» и задают новый пароль.
 */
class UnasCustomerUploadService
{
    /** Поля, которые повторно отправляем без значения, если UNAS их отверг (исходное значение — в комментарий). */
    public const DROP_PHONE = 'phone';

    public const DROP_BILLING_ADDRESS = 'billing';

    public const DROP_SHIPPING_ADDRESS = 'shipping';

    /** @var array<string, ?string> e-mail => дата самого раннего заказа (кэш, см. registrationDate) */
    private array $firstOrderAt = [];

    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * Какое поле убрать по тексту ошибки UNAS («Invalid contact phone: …», «Invalid billing address zip: …»,
     * «Shipping address missing»); пустой массив — ошибка не про данные, которые можно опустить.
     *
     * @return list<string>
     */
    public static function droppableFields(string $error): array
    {
        return match (true) {
            (bool) preg_match('~invalid\s+contact\s+(phone|mobile)~i', $error) => [self::DROP_PHONE],
            (bool) preg_match('~invalid\s+billing\s+address~i', $error) => [self::DROP_BILLING_ADDRESS],
            (bool) preg_match('~invalid\s+shipping\s+address~i', $error) => [self::DROP_SHIPPING_ADDRESS],
            // Один адрес без другого UNAS не принимает — тогда без адресов вовсе
            (bool) preg_match('~address\s+missing~i', $error) => [self::DROP_BILLING_ADDRESS, self::DROP_SHIPPING_ADDRESS],
            default => [],
        };
    }

    /**
     * @param  Builder<Customer>|array<int, int>  $customers
     * @return array{customers: int, jobs: int}
     */
    public function dispatch(Builder|array $customers): array
    {
        $query = $customers instanceof Builder ? $customers : Customer::query()->whereKey($customers);
        $ids = (clone $query)
            ->migratable() // администраторы старого шопа не переносятся
            ->where(fn (Builder $q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', Customer::UNAS_QUEUED))
            ->orderBy('id')
            ->pluck('id');

        if ($ids->isEmpty()) {
            return ['customers' => 0, 'jobs' => 0];
        }

        foreach ($ids->chunk(1000) as $chunk) {
            Customer::query()->whereKey($chunk)->update(['unas_status' => Customer::UNAS_QUEUED, 'unas_error' => null]);
        }

        $chunks = $ids->chunk(min(UnasApiClient::SET_CUSTOMER_MULTI_FROM - 1, max(1, (int) config('services.unas.customer_batch_size', 50))));

        foreach ($chunks as $chunk) {
            UploadCustomersToUnas::dispatch($chunk->values()->all());
        }

        return ['customers' => $ids->count(), 'jobs' => $chunks->count()];
    }

    /**
     * Отправляет пачку. Новые — action=add; если UNAS ответит, что email уже есть, — повтор как modify по email.
     *
     * @param  Collection<int, Customer>  $customers
     * @param  array<int, int>  $modifyByEmail  customer.id, которые уже есть в UNAS без известного ID (см. UploadCustomersToUnas)
     * @param  array<int, list<string>>  $drop  customer.id => поля, которые UNAS отверг (DROP_*)
     * @return array<int, array{id: ?int, status: string, error: ?string}> customer.id => результат
     */
    public function upload(Collection $customers, array $modifyByEmail = [], array $drop = []): array
    {
        $customers = $customers->values();
        $modifyByEmail = array_flip($modifyByEmail);
        /** @var array<int, string> $actions customer.id => add|modify (итоговое действие) */
        $actions = $customers->mapWithKeys(fn (Customer $customer): array => [
            $customer->id => $customer->unas_id || isset($modifyByEmail[$customer->id]) ? 'modify' : 'add',
        ])->all();
        $this->prefetchFirstOrders($customers);
        $payload = $customers->map(fn (Customer $customer): array => $this->payload($customer, $actions[$customer->id], $drop[$customer->id] ?? []))->all();

        $results = [];
        $retry = [];

        foreach ($this->client->setCustomers($payload) as $index => $result) {
            $customer = $customers[$index];
            $error = (string) $result['error'];

            // add → «уже есть»: повтор как modify по e-mail; modify по e-mail → «не найден»: повтор как add
            if ($result['status'] !== 'ok' && ! $customer->unas_id) {
                $switchTo = match (true) {
                    $actions[$customer->id] === 'add' && $this->isAlreadyExists($error) => 'modify',
                    $actions[$customer->id] === 'modify' && self::isNotFoundError($error) => 'add',
                    default => null,
                };

                if ($switchTo !== null) {
                    $actions[$customer->id] = $switchTo;
                    $retry[] = $customer;

                    continue;
                }
            }

            $results[$customer->id] = $result;
        }

        if ($retry !== []) {
            $retry = collect($retry);
            $payload = $retry->map(fn (Customer $customer): array => $this->payload($customer, $actions[$customer->id], $drop[$customer->id] ?? []))->all();

            foreach ($this->client->setCustomers($payload) as $index => $result) {
                $results[$retry[$index]->id] = $result;
            }
        }

        // Баллы отдельным modify — только для созданных через add (при modify баллы уже в запросе)
        $this->setPointsForCreated($customers->filter(fn (Customer $customer): bool => $actions[$customer->id] === 'add'), $results);

        return $results;
    }

    public static function isAlreadyExistsError(string $error): bool
    {
        return (bool) preg_match('~already|exist|létezik|foglalt|használatban~iu', $error)
            && ! self::isNotFoundError($error);
    }

    /** modify по e-mail для покупателя, которого нет в UNAS. */
    public static function isNotFoundError(string $error): bool
    {
        return (bool) preg_match('~not\s*found|not\s*exist|does\s*n.t\s*exist|no\s+such|nem\s+található|nem\s+létezik|unknown\s+customer~iu', $error);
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
    public function payload(Customer $customer, string $action, array $drop = []): array
    {
        $isCompany = $customer->company_name !== null;
        $notes = [$customer->admin_note, self::droppedTaxNumberNote($customer->tax_number)];

        $phones = [];

        foreach (['phone' => 'telefonszám', 'mobile' => 'mobil'] as $field => $label) {
            $raw = trim((string) $customer->{$field});
            $phones[$field] = in_array(self::DROP_PHONE, $drop, true) ? null : self::normalizePhone($raw);

            if ($raw !== '' && $phones[$field] === null) {
                $notes[] = "Régi {$label} (nem érvényes): {$raw}";
            }
        }

        $billingName = $isCompany ? $customer->company_name : $customer->billing_name;
        $invoice = in_array(self::DROP_BILLING_ADDRESS, $drop, true) ? []
            : self::addressNode($billingName, $customer->billing_zip, $customer->billing_city, $customer->billing_street, $customer->billing_country);
        $shipping = in_array(self::DROP_SHIPPING_ADDRESS, $drop, true) ? []
            : self::addressNode($customer->shipping_name, $customer->shipping_zip, $customer->shipping_city, $customer->shipping_street, $customer->shipping_country);

        foreach (['Számlázási' => [$invoice, 'billing'], 'Szállítási' => [$shipping, 'shipping']] as $label => [$address, $prefix]) {
            $raw = implode(', ', array_filter([
                $customer->{"{$prefix}_zip"}, $customer->{"{$prefix}_city"}, $customer->{"{$prefix}_street"}, $customer->{"{$prefix}_country"},
            ], fn (?string $value): bool => trim((string) $value) !== ''));

            if ($address === [] && $raw !== '') {
                $notes[] = "Régi {$label} cím (hiányos/érvénytelen): {$raw}";
            }
        }

        // UNAS требует оба адреса, если передан хотя бы один ("Shipping address missing" / "Billing address missing")
        if ($invoice === [] xor $shipping === []) {
            $invoice = $invoice ?: ['Name' => $billingName ?: ($shipping['Name'] ?? null)] + $shipping;
            $shipping = $shipping ?: ['Name' => $customer->shipping_name ?: ($invoice['Name'] ?? null)] + $invoice;
            $invoice = array_filter($invoice, fn (?string $value): bool => $value !== null && $value !== '');
            $shipping = array_filter($shipping, fn (?string $value): bool => $value !== null && $value !== '');
        }

        $node = [
            'Action' => $action,
            'Id' => $action === 'modify' ? $customer->unas_id : null,
            'Email' => $customer->email,
            'Contact' => [
                'Name' => $customer->name ?? $customer->billing_name,
                'Phone' => $phones['phone'],
                'Mobile' => $phones['mobile'],
                'Lang' => 'hu',
            ],
            'Addresses' => [
                'Invoice' => self::withTax($invoice, $customer->tax_number, $isCompany),
                'Shipping' => $shipping,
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
            'Comment' => implode("\n", array_filter($notes)) ?: null,
        ];

        if ((float) $customer->discount > 0) {
            $node['Discount'] = ['Total' => (float) $customer->discount];
        }

        // Дату регистрации UNAS принимает только при создании
        if ($action === 'add' && ($registration = $this->registrationDate($customer)) !== null) {
            $node['Dates'] = ['Registration' => $registration->format('Y.m.d H:i:s')];
        }

        return $node;
    }

    /**
     * Дата регистрации для UNAS: не позже первого заказа с этим e-mail (минус 1 секунда).
     *
     * Кабинет UNAS (shop_order_track.php) показывает только заказы, оформленные не раньше регистрации,
     * а в старом шопе аккаунт создавался при оформлении — на несколько секунд ПОСЛЕ заказа.
     * С исходной датой первый заказ (у некоторых — вся история) в кабинете не виден.
     */
    public function registrationDate(Customer $customer): ?CarbonInterface
    {
        $this->prefetchFirstOrders(collect([$customer]));
        $firstOrderAt = $this->firstOrderAt[$customer->email] ?? null;
        $beforeFirstOrder = $firstOrderAt === null ? null : Carbon::parse($firstOrderAt)->subSecond();

        if ($customer->registered_at === null || $beforeFirstOrder === null) {
            return $customer->registered_at ?? $beforeFirstOrder;
        }

        return $customer->registered_at->lt($beforeFirstOrder) ? $customer->registered_at : $beforeFirstOrder;
    }

    /**
     * Самый ранний заказ по e-mail — одним запросом на пачку.
     *
     * @param  Collection<int, Customer>  $customers
     */
    private function prefetchFirstOrders(Collection $customers): void
    {
        $emails = $customers->pluck('email')->filter()
            ->reject(fn (string $email): bool => array_key_exists($email, $this->firstOrderAt))
            ->unique()->values();

        if ($emails->isEmpty()) {
            return;
        }

        $found = Order::query()->whereIn('email', $emails)->groupBy('email')
            ->selectRaw('email, min(ordered_at) as first_at')->pluck('first_at', 'email');

        foreach ($emails as $email) {
            $this->firstOrderAt[$email] = $found[$email] ?? null;
        }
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

        $taxNumber = self::normalizeTaxNumber($taxNumber);

        return $address + array_filter([
            'TaxNumber' => $taxNumber,
            'CustomerType' => $isCompany || $taxNumber ? 'company' : 'private',
        ]);
    }

    /**
     * Венгерский налоговый номер в формате UNAS (12345678-1-12) или null.
     * UNAS отклоняет весь setCustomer/setOrder (HTTP 400 «Invalid vat number»), если номер не в этом формате.
     * В старой базе в поле часто мусор (город, телефон) — такие значения не отправляем.
     */
    public static function normalizeTaxNumber(?string $value): ?string
    {
        $digits = preg_replace('~[\s.\-/]~', '', (string) $value);

        if (! preg_match('~^(\d{8})([1-5])(\d{2})$~', $digits, $match)) {
            return null;
        }

        // Контрольная цифра — 8-я цифра основного номера: веса 9, 7, 3, 1 по кругу
        $sum = 0;

        foreach ([9, 7, 3, 1, 9, 7, 3] as $index => $weight) {
            $sum += (int) $match[1][$index] * $weight;
        }

        if ((10 - $sum % 10) % 10 !== (int) $match[1][7]) {
            return null;
        }

        return "{$match[1]}-{$match[2]}-{$match[3]}";
    }

    /**
     * Комментарий для админа, если налоговый номер из старой базы не удалось отправить.
     */
    public static function droppedTaxNumberNote(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' && $value !== '-' && self::normalizeTaxNumber($value) === null
            ? "Régi adószám mező (nem érvényes adószám): {$value}"
            : null;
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
        $zip = trim((string) $zip);
        $city = trim((string) $city);
        // UNAS: "Invalid billing address street: Orgona utca 1\a"
        $street = trim(str_replace('\\', '/', (string) $street));

        if ($zip === '' || $city === '' || $street === '') {
            return [];
        }

        $countryCode = LegacyWebshop::countryCode($country);

        if (in_array($countryCode, self::REJECTED_COUNTRY_CODES, true)) {
            $countryCode = null;
        }

        // Без кода страны (или для hu) UNAS проверяет индекс как венгерский — 4 цифры: "Invalid billing address zip: 273"
        if (($countryCode === null || $countryCode === 'hu') && ! preg_match('~^\d{4}$~', $zip)) {
            return [];
        }

        return array_filter([
            'Name' => $name,
            'ZIP' => $zip,
            'City' => $city,
            'Street' => $street,
            'Country' => $country,
            // "Invalid billing address country code: gb" — такие коды UNAS не принимает, страна остаётся текстом
            'CountryCode' => $countryCode,
        ], fn (?string $value): bool => $value !== null && $value !== '');
    }

    /** Коды стран, которые UNAS отклонил при импорте. */
    private const REJECTED_COUNTRY_CODES = ['gb'];

    /**
     * Телефон в виде, который примет UNAS, или null (тогда исходное значение уходит в комментарий).
     * Исправляет частые опечатки старой базы: «±36…», «÷36…», «*36…», буква O вместо нуля, обратный слеш.
     */
    public static function normalizePhone(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $value = preg_replace('~^[±÷*]~u', '+', $value);
        $value = str_replace(['\\'], '/', $value);
        // o/O между цифрами или в начале номера («o6 30…», «062o49o4167») — это ноль
        $value = preg_replace('~(?<=^|[\d\s])[oO](?=[\d\s]|$)~', '0', $value);

        if (! preg_match('~^\+?[\d\s()/.\-]{6,20}$~', $value)) {
            return null;
        }

        // UNAS отклоняет короткие номера («0620377», «001234567»): 06…/+36…/00… — не меньше 10 цифр, прочие — 8
        $digits = preg_replace('~\D~', '', $value);
        $min = preg_match('~^(\+|00|06)~', $value) ? 10 : 8;

        return strlen($digits) >= $min ? $value : null;
    }

    private function isAlreadyExists(string $error): bool
    {
        return self::isAlreadyExistsError($error);
    }
}
