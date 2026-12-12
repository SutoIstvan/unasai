<?php

namespace App\Console\Commands;

use App\Services\LegacyCouponMigrationService;
use Illuminate\Console\Command;

class ImportLegacyCoupons extends Command
{
    protected $signature = 'unas:import-coupons {--dry-run : Csak megmutatja, mi kerülne a UNAS-ba}';

    protected $description = 'A régi webshop kereskedelmi kuponjainak (nem REWARDS_) átvitele a UNAS-ba';

    public function handle(LegacyCouponMigrationService $service): int
    {
        $coupons = $service->sourceCoupons();

        $this->table(['#', 'Kód', 'Név', 'Típus', 'Érték', 'Min. rendelés', 'Kezdet', 'Lejárat', 'Limit (össz/vevő)', 'Aktív'], $coupons->map(fn (object $c): array => [
            $c->id, $c->code, $c->name, $c->type, $c->discount, $c->minimum_order, $c->start, $c->expire,
            "{$c->limit_per_coupon}/{$c->limit_per_user}", $c->active ? 'igen' : 'nem',
        ])->all());

        if ($this->option('dry-run')) {
            foreach ($coupons as $coupon) {
                $this->line(json_encode($service->payload($coupon), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            }

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($service->migrate() as $code => $error) {
            $error === null ? $this->info("{$code}: ok") : $this->error("{$code}: {$error}");
            $failed += $error === null ? 0 : 1;
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
