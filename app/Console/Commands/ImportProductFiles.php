<?php

namespace App\Console\Commands;

use App\Services\ProductFileService;
use Illuminate\Console\Command;

/**
 * CSV (id, product_id, filename, title) → product_files + Csatolmányok blokk a Tulajdonságok elején.
 */
class ImportProductFiles extends Command
{
    protected $signature = 'products:import-files
        {path : CSV fájl (id, product_id, filename, title)}
        {--base-url='.ProductFileService::DEFAULT_SOURCE_BASE_URL.' : Fájlok forrás URL-je}';

    protected $description = 'Csatolmányok importálása CSV-ből és linkek hozzáadása a termékek Tulajdonságok mezőjéhez';

    public function handle(ProductFileService $service): int
    {
        $import = $service->importCsv($this->argument('path'), (string) $this->option('base-url'));
        $links = $service->syncProductLinks();

        $this->info("Sorok: {$import['rows']} (új: {$import['created']}, frissítve: {$import['updated']}). Termékek frissítve: {$links['updated']}.");

        if ($links['missing'] !== []) {
            $this->warn('Hiányzó csv_id-k: '.implode(', ', $links['missing']));
        }

        return self::SUCCESS;
    }
}
