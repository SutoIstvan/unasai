<?php

namespace App\Services;

use App\Exceptions\UnasApiException;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Сверка переноса клиентов и заказов (ТЗ, п. 7.1 и 10): источник (MySQL) ↔ локальная база ↔ подтверждения UNAS.
 *
 * Массово читать UNAS нельзя (get* с несколькими записями банят уже после нескольких вызовов в час),
 * поэтому «в UNAS» = подтверждённые UNAS загрузки (unas_status=uploaded) плюс выборочная проверка
 * N случайных клиентов и заказов одиночными запросами.
 *
 * Результат — папка storage/app/reconciliation/<дата>/ с CSV (разделитель «;», UTF-8 с BOM для Excel) и ZIP.
 */
class MigrationReconciliationService
{
    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * @return array{dir: string, zip: string, summary: array<int, array<int, string|int|float>>}
     */
    public function build(int $sample = 0): array
    {
        $dir = storage_path('app/reconciliation/'.now()->format('Y-m-d_His'));
        File::ensureDirectoryExists($dir);

        $summary = array_merge(
            [['Terület', 'Mutató', 'Érték']],
            $this->customers($dir),
            $this->orders($dir),
        );

        if ($sample > 0) {
            $summary = array_merge($summary, $this->sample($dir, $sample));
        }

        $this->writeCsv("{$dir}/osszesito.csv", $summary);

        $zip = "{$dir}.zip";
        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach (File::files($dir) as $file) {
            $archive->addFile($file->getPathname(), $file->getFilename());
        }

        $archive->close();

        return ['dir' => $dir, 'zip' => $zip, 'summary' => $summary];
    }

    /**
     * @return array<int, array<int, string|int|float>>
     */
    private function customers(string $dir): array
    {
        $source = DB::connection('florapack');
        $local = Customer::query()->migratable()->get(['id', 'legacy_id', 'email', 'reward', 'unas_status', 'unas_error'])->keyBy('legacy_id');

        // Пропущенные при импорте (та же логика, что в CustomerImportService): администратор, некорректный или повторный e-mail
        $skipped = [['Régi ID', 'E-mail', 'Ok']];
        $seen = [];
        $sourceCount = 0;
        $sourcePoints = 0;
        $admins = 0;

        foreach ($source->table('ci_users')->orderBy('id')->select(['id', 'email', 'reward', 'group_id'])->cursor() as $row) {
            $sourceCount++;
            $sourcePoints += (int) $row->reward;
            $email = mb_strtolower(trim((string) $row->email));

            if ((int) $row->group_id === Customer::ADMIN_GROUP_ID) {
                $admins++;
                $skipped[] = [$row->id, $row->email, "Adminisztrátor — nem kerül át ({$row->reward} pont)"];
            } elseif (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $skipped[] = [$row->id, $row->email, 'Érvénytelen e-mail'];
            } elseif (isset($seen[$email])) {
                $skipped[] = [$row->id, $row->email, "Ismétlődő e-mail (megtartva: #{$seen[$email]})"];
            } else {
                $seen[$email] = $row->id;

                if (! $local->has($row->id)) {
                    $skipped[] = [$row->id, $row->email, 'Nincs importálva (futtasd az Importálás MySQL-ből-t)'];
                }
            }
        }

        $errors = [['Helyi ID', 'Régi ID', 'E-mail', 'Pont', 'UNAS státusz', 'Hiba']];

        foreach ($local as $customer) {
            if ($customer->unas_status !== Customer::UNAS_UPLOADED) {
                $errors[] = [$customer->id, $customer->legacy_id, $customer->email, $customer->reward, $customer->unas_status ?? 'nincs feltöltve', $customer->unas_error];
            }
        }

        $this->writeCsv("{$dir}/vasarlok_kihagyott.csv", $skipped);
        $this->writeCsv("{$dir}/vasarlok_nem_feltoltott.csv", $errors);

        $uploaded = $local->where('unas_status', Customer::UNAS_UPLOADED);

        return [
            ['Vásárlók', 'Forrás (ci_users)', $sourceCount],
            ['Vásárlók', 'Kihagyva: régi adminisztrátor', $admins],
            ['Vásárlók', 'Kihagyva: érvénytelen / ismétlődő e-mail, nem importált', count($skipped) - 1 - $admins],
            ['Vásárlók', 'Helyi adatbázisban', $local->count()],
            ['Vásárlók', 'UNAS-ba feltöltve', $uploaded->count()],
            ['Vásárlók', 'Hibás', $local->where('unas_status', Customer::UNAS_ERROR)->count()],
            ['Vásárlók', 'Még nincs feltöltve', $local->count() - $uploaded->count() - $local->where('unas_status', Customer::UNAS_ERROR)->count()],
            ['Hűségpontok', 'Forrás összesen (ci_users.reward)', $sourcePoints],
            ['Hűségpontok', 'Helyi összesen', (int) $local->sum('reward')],
            ['Hűségpontok', 'Feltöltött vásárlóknál', (int) $uploaded->sum('reward')],
            ['Hűségpontok', 'Pozitív egyenlegű vásárlók (helyi)', $local->where('reward', '>', 0)->count()],
        ];
    }

    /**
     * @return array<int, array<int, string|int|float>>
     */
    private function orders(string $dir): array
    {
        $source = DB::connection('florapack');
        $localIds = Order::query()->pluck('id', 'legacy_id');

        $skipped = [['Régi ID', 'Dátum', 'Ok']];
        $sourceCount = 0;
        $deleted = 0;

        foreach ($source->table('ci_orders')->orderBy('id')->select(['id', 'status', 'timestamp'])->cursor() as $row) {
            $sourceCount++;

            if ($localIds->has($row->id)) {
                continue;
            }

            $date = $row->timestamp ? date('Y-m-d H:i', (int) $row->timestamp) : '';

            if ($row->status === 'deleted') {
                $deleted++;
                $skipped[] = [$row->id, $date, 'Törölt rendelés'];
            } else {
                $skipped[] = [$row->id, $date, 'Üres kosár (nincs tétel) vagy még nincs importálva'];
            }
        }

        $errors = [['Helyi ID', 'Régi ID', 'Dátum', 'E-mail', 'Összeg', 'Régi státusz', 'UNAS státusz', 'Hiba']];
        $stats = ['local' => 0, 'unfinished' => 0, 'uploaded' => 0, 'error' => 0, 'pending' => 0, 'sum_all' => 0.0, 'sum_uploaded' => 0.0];

        foreach (Order::query()->orderBy('ordered_at')->select(['id', 'legacy_id', 'ordered_at', 'email', 'total_gross', 'legacy_status', 'unas_status', 'unas_error'])->cursor() as $order) {
            $stats['local']++;

            if ($order->legacy_status === 'unfinished') {
                $stats['unfinished']++;

                continue;
            }

            $stats['sum_all'] += (float) $order->total_gross;

            if ($order->unas_status === Order::UNAS_UPLOADED) {
                $stats['uploaded']++;
                $stats['sum_uploaded'] += (float) $order->total_gross;

                continue;
            }

            $stats[$order->unas_status === Order::UNAS_ERROR ? 'error' : 'pending']++;
            $errors[] = [$order->id, $order->legacy_id, $order->ordered_at?->format('Y-m-d H:i'), $order->email, $order->total_gross, $order->legacy_status, $order->unas_status ?? 'nincs feltöltve', $order->unas_error];
        }

        $this->writeCsv("{$dir}/rendelesek_kihagyott.csv", $skipped);
        $this->writeCsv("{$dir}/rendelesek_nem_feltoltott.csv", $errors);

        return [
            ['Rendelések', 'Forrás (ci_orders)', $sourceCount],
            ['Rendelések', 'Kihagyva: törölt', $deleted],
            ['Rendelések', 'Kihagyva: üres kosár / nem importált', count($skipped) - 1 - $deleted],
            ['Rendelések', 'Helyi adatbázisban', $stats['local']],
            ['Rendelések', 'Befejezetlen (nem kerül át)', $stats['unfinished']],
            ['Rendelések', 'UNAS-ba feltöltve', $stats['uploaded']],
            ['Rendelések', 'Hibás', $stats['error']],
            ['Rendelések', 'Még nincs feltöltve', $stats['pending']],
            ['Rendelések', 'Átvihető rendelések összege (Ft)', round($stats['sum_all'])],
            ['Rendelések', 'Feltöltött rendelések összege (Ft)', round($stats['sum_uploaded'])],
        ];
    }

    /**
     * Выборочная проверка в UNAS: баллы случайных клиентов и суммы случайных заказов.
     *
     * @return array<int, array<int, string|int|float>>
     */
    private function sample(string $dir, int $size): array
    {
        $rows = [['Típus', 'Helyi ID', 'Azonosító', 'Helyi érték', 'UNAS érték', 'Egyezik', 'Megjegyzés']];
        $mismatches = 0;
        $checked = 0;

        $customers = Customer::query()->where('unas_status', Customer::UNAS_UPLOADED)->inRandomOrder()->limit($size)->get();
        $orders = Order::query()->where('unas_status', Order::UNAS_UPLOADED)->whereNotNull('unas_key')->inRandomOrder()->limit($size)->get();

        foreach ($customers as $customer) {
            try {
                $remote = $this->client->findCustomerByEmail($customer->email);
            } catch (UnasApiException $exception) {
                $rows[] = ['Vásárló pont', $customer->id, $customer->email, $customer->reward, '', 'nem ellenőrizhető', $exception->getMessage()];

                continue;
            }

            $ok = $remote !== null && (int) $remote['points'] === (int) $customer->reward;
            $checked++;
            $mismatches += $ok ? 0 : 1;
            $rows[] = ['Vásárló pont', $customer->id, $customer->email, $customer->reward, $remote['points'] ?? 'nincs a UNAS-ban', $ok ? 'igen' : 'NEM', ''];
        }

        foreach ($orders as $order) {
            try {
                $remote = $this->client->findOrderByKey((string) $order->unas_key);
            } catch (UnasApiException $exception) {
                $rows[] = ['Rendelés összeg', $order->id, $order->unas_key, $order->total_gross, '', 'nem ellenőrizhető', $exception->getMessage()];

                continue;
            }

            // UNAS a végösszeget egész forintra kerekítve adja vissza
            $ok = $remote !== null && abs($remote['sum'] - (float) $order->total_gross) < 1;
            $checked++;
            $mismatches += $ok ? 0 : 1;
            $rows[] = ['Rendelés összeg', $order->id, $remote['key'] ?? $order->unas_key, $order->total_gross, $remote['sum'] ?? 'nincs a UNAS-ban', $ok ? 'igen' : 'NEM', "Régi #{$order->legacy_id}"];
        }

        $this->writeCsv("{$dir}/mintavetel_unas.csv", $rows);

        return [
            ['Mintavétel a UNAS-ból', 'Ellenőrizve', $checked],
            ['Mintavétel a UNAS-ból', 'Eltérés', $mismatches],
        ];
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function writeCsv(string $path, array $rows): void
    {
        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF");

        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($value): string => (string) $value, $row), ';', '"', '');
        }

        fclose($handle);
    }
}
