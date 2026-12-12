<?php

namespace App\Console\Commands;

use App\Services\MigrationReconciliationService;
use Illuminate\Console\Command;

class ReconcileMigration extends Command
{
    protected $signature = 'unas:reconcile {--sample=0 : Сколько случайных клиентов и заказов проверить прямо в UNAS (одиночными запросами)}';

    protected $description = 'Сверка переноса клиентов и заказов: источник ↔ локальная база ↔ UNAS (CSV + ZIP в storage/app/reconciliation)';

    public function handle(MigrationReconciliationService $service): int
    {
        $result = $service->build(max(0, (int) $this->option('sample')));
        $summary = $result['summary'];

        $this->table(array_shift($summary), $summary);
        $this->info("CSV: {$result['dir']}");
        $this->info("ZIP: {$result['zip']}");

        return self::SUCCESS;
    }
}
