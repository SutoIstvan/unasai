<?php

namespace App\Services;

use App\Models\LegacyCategory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Перенос «коммерческих» купонов старого шопа (ci_coupons без префикса REWARDS_) в UNAS (setCoupon).
 *
 * REWARDS_-купоны (обмен баллов) НЕ переносятся: баллы перенесены на счета клиентов,
 * а в UNAS списание баллов работает через программу лояльности.
 */
class LegacyCouponMigrationService
{
    /** ci_coupons.type → UNAS Type */
    private const TYPES = [1 => 'percent', 2 => 'amount'];

    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * @return Collection<int, object>
     */
    public function sourceCoupons(): Collection
    {
        return DB::connection('florapack')->table('ci_coupons')
            // substr вместо LIKE 'REWARDS\_%': экранирование «_» в LIKE у MySQL и SQLite разное
            ->whereRaw("substr(code, 1, 8) <> 'REWARDS_'")
            ->orderBy('id')
            ->get();
    }

    /**
     * Дерево setCoupon для одного купона.
     *
     * @return array<string, mixed>
     */
    public function payload(object $coupon, string $action = 'add'): array
    {
        $type = self::TYPES[(int) $coupon->type] ?? throw new RuntimeException("Ismeretlen kupontípus ({$coupon->type}) a #{$coupon->id} kuponnál.");
        $categories = $this->categories($coupon);
        $comment = "Régi webshop kupon #{$coupon->id}: {$coupon->name}";

        if (! $coupon->active) {
            $comment .= ' (a régi webshopban inaktív volt)';
        }

        $node = [
            'Action' => $action,
            'Id' => $coupon->code,
            // Ограничение по категориям возможно только у «скидки на товар»
            'BaseType' => $categories === [] ? 'total' : 'product',
            'Type' => $type,
            'Template' => $action === 'add' ? 'no' : null,
            'Value' => self::number($coupon->discount),
            'Dates' => ['Date' => [
                'Start' => self::date($coupon->start),
                'End' => self::date($coupon->expire),
            ]],
            // 0 в старом шопе = без ограничения: не отправляем, остаётся настройка UNAS по умолчанию
            'MaxUsabilityInOrders' => (int) $coupon->limit_per_coupon > 0 ? (string) $coupon->limit_per_coupon : null,
            'MaxUsabilityPerCustomer' => (int) $coupon->limit_per_user > 0 ? (string) $coupon->limit_per_user : null,
            'UsabilityForNewCustomers' => 'everyone',
            'AllowedForSubscriber' => 'everyone',
            'MinimumOrderValue' => (int) $coupon->minimum_order > 0 ? (string) (int) $coupon->minimum_order : null,
            'Comment' => $comment,
        ];

        // Интервал «- … -» UNAS отклоняет (add error) — купон без срока отправляем без Dates
        if ($node['Dates']['Date'] === ['Start' => '-', 'End' => '-']) {
            unset($node['Dates']);
        }

        if ($categories !== []) {
            $node['UsableFor'] = ['Categories' => ['Category' => array_map(fn (int $id): array => ['Id' => (string) $id], $categories)]];
        }

        return $node;
    }

    /**
     * Отправляет все купоны одним setCoupon (у UNAS лимит 30 вызовов/час независимо от количества).
     * Уже существующий код повторяется как modify.
     *
     * @return array<string, ?string> code => null (ok) | ошибка
     */
    public function migrate(): array
    {
        $coupons = $this->sourceCoupons()->values();
        $results = [];
        $retry = [];

        foreach ($this->client->setCouponsTree($coupons->map(fn (object $coupon): array => $this->payload($coupon))->all()) as $index => $result) {
            $coupon = $coupons[$index];

            if ($result['status'] !== 'ok' && preg_match('~already|exist|létezik|foglalt~iu', (string) $result['error'])) {
                $retry[] = $coupon;

                continue;
            }

            $results[$coupon->code] = $result['status'] === 'ok' ? null : (string) $result['error'];
        }

        if ($retry !== []) {
            foreach ($this->client->setCouponsTree(array_map(fn (object $coupon): array => $this->payload($coupon, 'modify'), $retry)) as $index => $result) {
                $results[$retry[$index]->code] = $result['status'] === 'ok' ? null : (string) $result['error'];
            }
        }

        return $results;
    }

    /**
     * UNAS-ID категорий, к которым привязан купон (ci_coupon_restrictions → legacy_categories.unas_id).
     *
     * @return list<int>
     */
    private function categories(object $coupon): array
    {
        if (! $coupon->restrict_to_categories) {
            return [];
        }

        $legacyIds = DB::connection('florapack')->table('ci_coupon_restrictions')
            ->where('coupon_id', $coupon->id)
            ->pluck('category_id');

        $unasIds = LegacyCategory::query()->whereIn('legacy_id', $legacyIds)->whereNotNull('unas_id')->pluck('unas_id');

        if ($unasIds->count() !== $legacyIds->count()) {
            throw new RuntimeException("A #{$coupon->id} kupon kategóriái közül nem mindegyik van a UNAS-ban ({$legacyIds->implode(', ')}).");
        }

        return $unasIds->map(fn ($id): int => (int) $id)->values()->all();
    }

    private static function number(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /** Дата UNAS «YYYY.MM.DD HH:MM:SS» или «-» (открытый интервал). */
    private static function date(?string $value): string
    {
        if ($value === null || $value === '' || str_starts_with($value, '0000') || str_starts_with($value, '1970-01-01')) {
            return '-';
        }

        return date('Y.m.d H:i:s', strtotime($value));
    }
}
