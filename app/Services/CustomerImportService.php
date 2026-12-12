<?php

namespace App\Services;

use App\Models\Customer;
use App\Support\LegacyWebshop;
use Illuminate\Support\Facades\DB;

/**
 * Импорт пользователей старого вебшопа (MySQL florapack_webshop) в локальную таблицу customers.
 * Повторный импорт обновляет данные; UNAS-статус сбрасывается только у изменившихся записей.
 */
class CustomerImportService
{
    /** Поля, изменение которых требует повторной отправки в UNAS. */
    private const SYNCED_FIELDS = [
        'email', 'name', 'phone', 'mobile', 'active', 'reward', 'discount', 'newsletter',
        'billing_name', 'billing_zip', 'billing_city', 'billing_street', 'billing_country', 'tax_number', 'company_name',
        'shipping_name', 'shipping_zip', 'shipping_city', 'shipping_street', 'shipping_country', 'admin_note',
    ];

    /**
     * @return array{rows: int, created: int, updated: int, unchanged: int, skipped: int, admins: int}
     */
    public function import(): array
    {
        $source = DB::connection('florapack');
        $subscribers = $source->table('ci_newsletter_subscribers')
            ->where('active', 1)
            ->pluck('email')
            ->map(fn (string $email): string => mb_strtolower(trim($email)))
            ->flip();

        $stats = ['rows' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'admins' => 0];
        $seenEmails = [];
        $orderAddresses = $this->latestOrderAddresses();

        $source->table('ci_users as u')
            ->leftJoin('ci_profiles as p', 'p.uid', '=', 'u.id')
            ->select('u.id', 'u.email', 'u.group_id', 'u.created', 'u.last_login', 'u.active', 'u.discount', 'u.reward', 'p.*')
            ->orderBy('u.id')
            ->chunk(1000, function ($rows) use (&$stats, &$seenEmails, $subscribers, $orderAddresses): void {
                DB::transaction(function () use ($rows, &$stats, &$seenEmails, $subscribers, $orderAddresses): void {
                    foreach ($rows as $row) {
                        $stats['rows']++;
                        $email = mb_strtolower(trim((string) $row->email));

                        // Администраторы старого шопа не переносятся (ТЗ). Ранее импортированную, но не отправленную
                        // запись удаляем; отправленную оставляем — её нужно удалить в UNAS вручную.
                        if ((int) $row->group_id === Customer::ADMIN_GROUP_ID) {
                            Customer::query()->where('legacy_id', $row->id)->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', Customer::UNAS_UPLOADED))->delete();
                            $stats['admins']++;

                            continue;
                        }

                        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || isset($seenEmails[$email])) {
                            $stats['skipped']++;

                            continue;
                        }

                        $seenEmails[$email] = true;
                        $data = $this->withOrderAddress(
                            $this->map($row, $email, $subscribers->has($email)),
                            $orderAddresses[(int) $row->id] ?? null,
                        );
                        $customer = Customer::query()->firstWhere('legacy_id', $row->id);

                        if ($customer === null) {
                            Customer::query()->create($data);
                            $stats['created']++;

                            continue;
                        }

                        $customer->fill($data);

                        if (! $customer->isDirty()) {
                            $stats['unchanged']++;

                            continue;
                        }

                        // Уже отправленный покупатель изменился — отправим заново
                        if ($customer->isDirty(self::SYNCED_FIELDS) && $customer->unas_status === Customer::UNAS_UPLOADED) {
                            $customer->unas_status = null;
                        }

                        $customer->save();
                        $stats['updated']++;
                    }
                });
            });

        return $stats;
    }

    /**
     * Адреса из последнего оформленного заказа каждого пользователя: user_id => user_datas.
     * В ~9500 профилях нет улицы, а в заказах адрес полный.
     *
     * @return array<int, array<string, mixed>>
     */
    private function latestOrderAddresses(): array
    {
        $addresses = [];

        DB::connection('florapack')->table('ci_orders')
            ->where('user_id', '>', 0)
            ->where('closed', 1)
            ->where('status', '!=', 'deleted')
            ->orderBy('id') // более поздний заказ перезапишет ранний
            ->select('id', 'user_id', 'user_datas')
            ->chunk(2000, function ($rows) use (&$addresses): void {
                foreach ($rows as $row) {
                    $data = LegacyWebshop::unserialize($row->user_datas);

                    if ($data !== null && LegacyWebshop::street($data, 'billing') !== null) {
                        $addresses[(int) $row->user_id] = $data;
                    }
                }
            });

        return $addresses;
    }

    /**
     * Если в профиле неполный адрес (нет индекса, города или улицы) — берём его из последнего заказа.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $order
     * @return array<string, mixed>
     */
    private function withOrderAddress(array $data, ?array $order): array
    {
        if ($order === null) {
            return $data;
        }

        foreach (['billing', 'shipping'] as $prefix) {
            if ($data["{$prefix}_zip"] !== null && $data["{$prefix}_city"] !== null && $data["{$prefix}_street"] !== null) {
                continue;
            }

            $street = LegacyWebshop::street($order, $prefix);
            $zip = LegacyWebshop::zip($order["{$prefix}_zip_code"] ?? null);
            $city = LegacyWebshop::clean($order["{$prefix}_settlement"] ?? null);

            if ($street === null || $zip === null || $city === null) {
                continue;
            }

            $data["{$prefix}_name"] = LegacyWebshop::clean($order["{$prefix}_name"] ?? null) ?? $data["{$prefix}_name"];
            $data["{$prefix}_zip"] = $zip;
            $data["{$prefix}_city"] = $city;
            $data["{$prefix}_street"] = $street;
            $data["{$prefix}_country"] = LegacyWebshop::clean($order["{$prefix}_country"] ?? null) ?? $data["{$prefix}_country"];
        }

        if ($data['tax_number'] === null) {
            $data['tax_number'] = LegacyWebshop::clean($order['vat_number'] ?? null);
        }

        return $data;
    }

    private function map(object $row, string $email, bool $newsletter): array
    {
        $name = $this->clean(trim(((string) $row->last_name).' '.((string) $row->first_name)))
            ?? $this->clean($row->billing_name);

        return [
            'legacy_id' => (int) $row->id,
            'email' => $email,
            'name' => $name,
            'phone' => $this->clean($row->phone),
            'mobile' => $this->clean($row->mobile),
            'active' => (bool) $row->active,
            'reward' => (int) $row->reward,
            'discount' => (float) $row->discount,
            'newsletter' => $newsletter,
            'legacy_group_id' => $row->group_id ? (int) $row->group_id : null,

            'billing_name' => $this->clean($row->billing_name) ?? $name,
            'billing_zip' => $this->zip($row->billing_zip_code),
            'billing_city' => $this->clean($row->billing_settlement),
            'billing_street' => $this->street($row, 'billing'),
            'billing_country' => $this->clean($row->billing_country),
            'tax_number' => $this->clean($row->vat_number),
            'company_name' => $this->clean($row->company_name),

            'shipping_name' => $this->clean($row->shipping_name) ?? $name,
            'shipping_zip' => $this->zip($row->shipping_zip_code),
            'shipping_city' => $this->clean($row->shipping_settlement),
            'shipping_street' => $this->street($row, 'shipping'),
            'shipping_country' => $this->clean($row->shipping_country),

            'admin_note' => $this->clean($row->admin_note),
            'registered_at' => $row->created ? date('Y-m-d H:i:s', (int) $row->created) : null,
            'last_login_at' => $row->last_login ? date('Y-m-d H:i:s', (int) $row->last_login) : null,
        ];
    }

    private function street(object $row, string $prefix): ?string
    {
        return LegacyWebshop::street($row, $prefix);
    }

    private function zip(mixed $value): ?string
    {
        return LegacyWebshop::zip($value);
    }

    private function clean(mixed $value): ?string
    {
        return LegacyWebshop::clean($value);
    }
}
