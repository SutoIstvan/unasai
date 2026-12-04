<?php

namespace App\Services;

use App\Models\Order;
use App\Support\LegacyWebshop;
use Illuminate\Support\Facades\DB;

/**
 * Импорт заказов старого вебшопа (ci_orders) в локальную таблицу orders.
 *
 * Пропускаются: удалённые (status=deleted) и заказы с пустой корзиной.
 * Неоформленные (closed=0) импортируются со статусом «unfinished», но «Összes feltöltése» их не отправляет.
 */
class OrderImportService
{
    /**
     * @return array{rows: int, created: int, updated: int, unchanged: int, skipped: int}
     */
    public function import(): array
    {
        $stats = ['rows' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0];

        DB::connection('florapack')->table('ci_orders')
            ->where('status', '!=', 'deleted')
            ->orderBy('id')
            ->chunk(500, function ($rows) use (&$stats): void {
                DB::transaction(function () use ($rows, &$stats): void {
                    foreach ($rows as $row) {
                        $stats['rows']++;
                        $data = $this->map($row);

                        if ($data === null) {
                            $stats['skipped']++;

                            continue;
                        }

                        $order = Order::query()->firstWhere('legacy_id', $row->id);

                        if ($order === null) {
                            Order::query()->create($data);
                            $stats['created']++;

                            continue;
                        }

                        // Уже отправленный заказ не трогаем — в UNAS повторно его не создать
                        if ($order->unas_status === Order::UNAS_UPLOADED) {
                            $stats['unchanged']++;

                            continue;
                        }

                        $order->fill($data);

                        if (! $order->isDirty()) {
                            $stats['unchanged']++;

                            continue;
                        }

                        $order->save();
                        $stats['updated']++;
                    }
                });
            });

        return $stats;
    }

    private function map(object $row): ?array
    {
        // cart_contents_admin — корзина после правок администратора (итоговый состав заказа)
        $cart = LegacyWebshop::unserialize($row->cart_contents_admin) ?? LegacyWebshop::unserialize($row->cart_contents);
        $items = $cart === null ? [] : $this->items($cart);

        if ($items === []) {
            return null;
        }

        $customer = LegacyWebshop::unserialize($row->user_datas) ?? [];
        $email = mb_strtolower(trim((string) ($customer['email'] ?? '')));
        $name = LegacyWebshop::clean(trim(($customer['last_name'] ?? '').' '.($customer['first_name'] ?? '')))
            ?? LegacyWebshop::clean($customer['billing_name'] ?? null);

        $itemsTotal = array_sum(array_map(fn (array $item): float => $item['qty'] * $item['price_gross'], $items));
        $notes = array_filter([LegacyWebshop::clean($row->admin_note), LegacyWebshop::clean($row->admin_note2)]);

        return [
            'legacy_id' => (int) $row->id,
            'legacy_user_id' => $row->user_id ? (int) $row->user_id : null,
            'legacy_status' => (int) $row->closed === 0 ? 'unfinished' : (string) $row->status,
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
            'name' => $name,
            'ordered_at' => $row->timestamp ? date('Y-m-d H:i:s', (int) $row->timestamp) : null,
            'payment_option_id' => $row->payment_option_id ?: null,
            'transport_option_id' => $row->transport_option_id ?: null,
            'shipping_cost' => (int) $row->shipping_cost,
            'total_gross' => round($itemsTotal + (int) $row->shipping_cost, 2),
            'items_count' => count(array_filter($items, fn (array $item): bool => $item['type'] === 'product')),
            'items' => $items,
            'customer_data' => $customer,
            'user_note' => LegacyWebshop::clean($row->user_note),
            'admin_note' => $notes === [] ? null : implode("\n", $notes),
        ];
    }

    /**
     * Строки корзины CodeIgniter Cart → тетели заказа. Купоны/«Hűségprogram» (id COUPON_*, отрицательная цена) — скидки.
     *
     * @param  array<string, mixed>  $cart
     * @return array<int, array{sku: ?string, name: string, qty: float, price_gross: float, type: string}>
     */
    private function items(array $cart): array
    {
        $items = [];

        foreach ($cart as $line) {
            if (! is_array($line) || ! isset($line['rowid'])) {
                continue; // total_items, cart_total
            }

            $price = (float) ($line['price'] ?? 0);
            $qty = (float) ($line['qty'] ?? 1);
            $isDiscount = str_starts_with((string) ($line['id'] ?? ''), 'COUPON_') || $price < 0;
            $sku = LegacyWebshop::clean($line['options']['Cikkszám'] ?? null);
            $name = LegacyWebshop::clean($line['name'] ?? null) ?? 'Tétel';

            // В названии старого шопа в конце дописан артикул: "Termék neve / 28636"
            if ($sku !== null && str_ends_with($name, ' / '.$sku)) {
                $name = mb_substr($name, 0, mb_strlen($name) - mb_strlen(' / '.$sku));
            }

            if ($isDiscount) {
                $code = LegacyWebshop::clean($line['options']['Kuponkód'] ?? null);
                $name .= $code ? " ({$code})" : '';
            }

            $items[] = [
                'sku' => $isDiscount ? null : $sku,
                'name' => $name,
                'qty' => $qty > 0 ? $qty : 1,
                'price_gross' => round($price, 2),
                'type' => $isDiscount ? 'discount' : 'product',
            ];
        }

        return $items;
    }
}
