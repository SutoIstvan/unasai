<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\LegacyProduct;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Перенос избранного (ci_users_products) в UNAS: setCustomer → Favourites (Operation=replace, Items/Item/Sku).
 *
 * Переносятся только пары «клиент есть в UNAS» + «товар есть в UNAS». Пропускаются администраторы
 * (не переносятся как клиенты), удалённые аккаунты и товары, удалённые в старом шопе.
 */
class LegacyFavouritesMigrationService
{
    /** Пачка клиентов на один setCustomer (100 UNAS уже считает «массовым» вызовом, 30/час). */
    private const BATCH = 50;

    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * favourites: customer.id => список SKU; customers: customer.id => Customer.
     *
     * @return array{favourites: array<int, list<string>>, customers: Collection<int, Customer>, skipped: array<string, int>}
     */
    public function plan(): array
    {
        $rows = DB::connection('florapack')->table('ci_users_products')->orderBy('user_id')->orderBy('product_id')->get();
        $customers = Customer::query()->whereIn('legacy_id', $rows->pluck('user_id')->unique())->whereNotNull('unas_id')
            ->get(['id', 'legacy_id', 'unas_id', 'email'])->keyBy('legacy_id');
        // У товара может быть несколько версий (отдельные товары в UNAS) — в избранное идут все
        $skus = LegacyProduct::query()->whereIn('legacy_id', $rows->pluck('product_id')->unique())->whereNotNull('unas_id')
            ->get(['legacy_id', 'sku'])->groupBy('legacy_id')
            ->map(fn (Collection $versions): array => $versions->pluck('sku')->filter()->map(fn ($sku): string => (string) $sku)->values()->all());

        $favourites = [];
        $skipped = ['customer' => 0, 'product' => 0];

        foreach ($rows as $row) {
            $customer = $customers->get($row->user_id);
            $versionSkus = $skus->get($row->product_id, []);

            if ($customer === null) {
                $skipped['customer']++;

                continue;
            }

            if ($versionSkus === []) {
                $skipped['product']++;

                continue;
            }

            $favourites[$customer->id] = [...$favourites[$customer->id] ?? [], ...$versionSkus];
        }

        $favourites = array_map(fn (array $list): array => array_values(array_unique($list)), $favourites);

        return ['favourites' => $favourites, 'customers' => $customers->keyBy('id'), 'skipped' => $skipped];
    }

    /**
     * @param  list<string>  $skus
     * @return array<string, mixed>
     */
    public static function payload(Customer $customer, array $skus): array
    {
        return [
            'Action' => 'modify',
            'Id' => $customer->unas_id,
            'Email' => $customer->email,
            'Favourites' => [
                'Operation' => 'replace',
                'Items' => ['Item' => array_map(fn (string $sku): array => ['Sku' => $sku], $skus)],
            ],
        ];
    }

    /**
     * @return array{customers: int, items: int, errors: array<string, string>}
     */
    public function migrate(): array
    {
        ['favourites' => $favourites, 'customers' => $customers] = $this->plan();
        $errors = [];
        $done = 0;

        foreach (array_chunk($favourites, self::BATCH, true) as $chunk) {
            $batch = collect($chunk)->map(fn (array $skus, int $customerId): array => [$customers[$customerId], $skus])->values();
            $results = $this->client->setCustomers($batch->map(fn (array $pair): array => self::payload(...$pair))->all());

            foreach ($results as $index => $result) {
                $result['status'] === 'ok' ? $done++ : $errors[$batch[$index][0]->email] = (string) $result['error'];
            }
        }

        return ['customers' => $done, 'items' => array_sum(array_map('count', $favourites)), 'errors' => $errors];
    }
}
