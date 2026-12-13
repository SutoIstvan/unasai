<?php

namespace App\Console\Commands;

use App\Services\LegacyFavouritesMigrationService;
use Illuminate\Console\Command;

class ImportLegacyFavourites extends Command
{
    protected $signature = 'unas:import-favourites {--dry-run : Csak összesítést mutat}';

    protected $description = 'A régi webshop kedvenc termékeinek (ci_users_products) átvitele a UNAS-ba';

    public function handle(LegacyFavouritesMigrationService $service): int
    {
        ['favourites' => $favourites, 'skipped' => $skipped] = $service->plan();

        $this->table(['', 'Darab'], [
            ['Vásárló kedvencekkel', count($favourites)],
            ['Kedvenc tétel (átvihető)', array_sum(array_map('count', $favourites))],
            ['Kihagyva: vásárló nincs a UNAS-ban (admin / törölt fiók)', $skipped['customer']],
            ['Kihagyva: termék nincs a UNAS-ban (törölt termék)', $skipped['product']],
        ]);

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $result = $service->migrate();
        $this->info("Feltöltve: {$result['customers']} vásárló, {$result['items']} tétel.");

        foreach ($result['errors'] as $email => $error) {
            $this->error("{$email}: {$error}");
        }

        return $result['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
