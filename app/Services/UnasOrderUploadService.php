<?php

namespace App\Services;

use App\Jobs\UploadOrdersToUnas;
use App\Models\LegacyProduct;
use App\Models\Order;
use App\Support\LegacyWebshop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Перенос истории заказов в UNAS (setOrder, action=add).
 *
 * - Письма покупателю/админу НЕ отправляются (OrderEmail/StatusEmail = no).
 * - Заказ привязывается к покупателю UNAS по e-mail — сначала нужно загрузить покупателей.
 * - Уже созданный заказ (есть unas_key) повторно не отправляется: Key в UNAS выдаётся новый, дубль не распознать.
 */
class UnasOrderUploadService
{
    /** Статус старого шопа → название статуса в UNAS (Beállítások → Rendelés státuszok). */
    private const STATUS_MAP = [
        'product_is_complete' => 'Megrendelés lezárva',
        'completed' => 'Megrendelés lezárva',
        'all' => 'Megrendelés lezárva',
        'unprocessed' => 'Megrendelés lezárva',
        'in_progress' => 'Visszaigazolva',
        'unfinished' => 'Feldolgozásra vár',
    ];

    /** Статусы, которые считаем оплаченными. */
    private const PAID_STATUSES = ['product_is_complete', 'completed', 'all', 'unprocessed'];

    /** ci_payment_modes.id → способ оплаты UNAS. */
    private const PAYMENT_MAP = [
        1 => ['Name' => 'Készpénzzel a helyszínen', 'Type' => 'cash'],
        2 => ['Name' => 'Utánvéttel', 'Type' => 'cod'],
        3 => ['Name' => 'Bankkártya (Borgun)', 'Type' => 'bankcard'],
        4 => ['Name' => 'Előre utalással', 'Type' => 'transfer'],
        5 => ['Name' => 'Cetelem hitel', 'Type' => 'other'],
    ];

    /** ci_transport_option.id → способ доставки UNAS. */
    private const SHIPPING_MAP = [
        1 => 'Személyes átvétel az üzletünkben',
        2 => 'Futárral',
        3 => 'Futárral',
        4 => 'Személyes átvétel az üzletünkben',
        5 => 'Postai csomagfeladással',
        6 => 'Postai csomagfeladással',
    ];

    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * @param  Builder<Order>|array<int, int>  $orders
     * @return array{orders: int, jobs: int}
     */
    public function dispatch(Builder|array $orders): array
    {
        $query = $orders instanceof Builder ? $orders : Order::query()->whereKey($orders);
        $ids = (clone $query)
            ->whereNull('unas_key')
            ->where(fn (Builder $q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', Order::UNAS_QUEUED))
            ->orderBy('ordered_at')
            ->orderBy('id')
            ->pluck('id');

        if ($ids->isEmpty()) {
            return ['orders' => 0, 'jobs' => 0];
        }

        foreach ($ids->chunk(1000) as $chunk) {
            Order::query()->whereKey($chunk)->update(['unas_status' => Order::UNAS_QUEUED, 'unas_error' => null]);
        }

        $chunks = $ids->chunk(min(100, max(1, (int) config('services.unas.order_batch_size', 50))));

        foreach ($chunks as $chunk) {
            UploadOrdersToUnas::dispatch($chunk->values()->all());
        }

        return ['orders' => $ids->count(), 'jobs' => $chunks->count()];
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array<int, array{key: ?string, status: string, error: ?string}> order.id => результат
     */
    public function upload(Collection $orders): array
    {
        $orders = $orders->values();
        $results = [];

        foreach ($this->client->setOrders($orders->map(fn (Order $order): array => $this->payload($order))->all()) as $index => $result) {
            $results[$orders[$index]->id] = $result;
        }

        return $results;
    }

    /**
     * Дерево XML-тегов setOrder.
     *
     * @return array<string, mixed>
     */
    public function payload(Order $order): array
    {
        $data = $order->customer_data ?? [];
        $get = fn (string $key): ?string => LegacyWebshop::clean($data[$key] ?? null);
        $isPaid = in_array($order->legacy_status, self::PAID_STATUSES, true);
        $total = (float) $order->total_gross;
        $taxNumber = $get('vat_number');

        $comments = [['Type' => 'admin', 'Text' => "Régi webshop rendelés #{$order->legacy_id}"]];

        if ($order->admin_note) {
            $comments[] = ['Type' => 'admin', 'Text' => $order->admin_note];
        }

        if ($order->user_note) {
            $comments[] = ['Type' => 'customer', 'Text' => $order->user_note];
        }

        $payment = self::PAYMENT_MAP[(int) $order->payment_option_id] ?? null;
        $shipping = self::SHIPPING_MAP[(int) $order->transport_option_id] ?? null;

        return [
            'Action' => 'add',
            'Date' => $order->ordered_at?->format('Y.m.d H:i:s'),
            'Lang' => 'hu',
            'Currency' => 'HUF',
            'Status' => self::STATUS_MAP[$order->legacy_status] ?? 'Megrendelés lezárva',
            'StatusEmail' => 'no',
            'OrderEmail' => ['Admin' => 'no', 'Customer' => 'no'],
            'Seen' => 'yes',
            'Customer' => [
                'Email' => $order->email,
                'Contact' => [
                    'Name' => $order->name,
                    'Phone' => $get('phone'),
                ],
                'Addresses' => [
                    'Invoice' => UnasCustomerUploadService::withTax(UnasCustomerUploadService::addressNode(
                        $get('billing_name') ?? $order->name,
                        LegacyWebshop::zip($data['billing_zip_code'] ?? null),
                        $get('billing_settlement'),
                        LegacyWebshop::street($data, 'billing'),
                        $get('billing_country'),
                    ), $taxNumber),
                    'Shipping' => UnasCustomerUploadService::addressNode(
                        $get('shipping_name') ?? $order->name,
                        LegacyWebshop::zip($data['shipping_zip_code'] ?? null),
                        $get('shipping_settlement'),
                        LegacyWebshop::street($data, 'shipping'),
                        $get('shipping_country'),
                    ),
                ],
            ],
            'Payment' => $payment === null ? null : $payment + array_filter([
                'Status' => $isPaid ? 'paid' : 'unpaid',
                'Paid' => $isPaid ? $total : null,
            ]),
            'Shipping' => $shipping === null ? null : ['Name' => $shipping],
            'Items' => ['Item' => $this->items($order)],
            'Comments' => ['Comment' => $comments],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function items(Order $order): array
    {
        $items = [];
        // Артикулы, исправленные при импорте каталога ("Ecolat 2514" → "Ecolat-2514"), иначе UNAS отклонит строку
        $skuMap = LegacyProduct::query()
            ->whereIn('sku_original', array_filter(array_column($order->items, 'sku')))
            ->pluck('sku', 'sku_original');

        foreach ($order->items as $item) {
            $isDiscount = $item['type'] === 'discount';

            $items[] = [
                // Спец-идентификаторы UNAS для нетоварных строк
                'Id' => $isDiscount ? 'discount-amount' : null,
                'Sku' => $isDiscount ? 'discount-amount' : ($skuMap[$item['sku']] ?? $item['sku']),
                'Name' => $item['name'],
                'Unit' => $isDiscount ? null : 'db',
                'Quantity' => $item['qty'],
                'PriceNet' => $this->net($item['price_gross']),
                'PriceGross' => $item['price_gross'],
            ];
        }

        if ($order->shipping_cost > 0) {
            $items[] = [
                'Id' => 'shipping-cost',
                'Sku' => 'shipping-cost',
                'Name' => 'Szállítási költség',
                'Quantity' => 1,
                'PriceNet' => $this->net($order->shipping_cost),
                'PriceGross' => $order->shipping_cost,
            ];
        }

        return $items;
    }

    private function net(float|int $gross): float
    {
        $vat = (float) rtrim((string) config('services.unas.vat', '27%'), '%');

        return round($gross / (1 + $vat / 100), 2);
    }
}
