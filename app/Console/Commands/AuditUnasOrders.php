<?php

namespace App\Console\Commands;

use App\Exceptions\UnasRateLimitException;
use App\Models\Order;
use App\Services\UnasApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Поиск дублей заказов в UNAS после массового импорта.
 *
 * Дубли возникают, когда UNAS отвечает на пачку setOrder ошибкой (HTTP 400), но часть заказов всё же создаёт,
 * а задача отправляет их повторно. Каждый импортированный заказ несёт в комментарии «Régi webshop rendelés #N»,
 * поэтому копии однозначно сопоставляются с локальным заказом:
 *  - копия с ключом, записанным локально, — основная;
 *  - если локально ключа нет (заказ ещё в очереди/с ошибкой) — основной становится первая копия, ключ записывается;
 *  - остальные копии — дубли (CSV, удаление только с --delete).
 */
class AuditUnasOrders extends Command
{
    protected $signature = 'unas:audit-orders
        {--since= : Заказы, изменённые после этого времени (например "2026-12-11 16:00" UTC)}
        {--fresh : Скачать список заново (иначе продолжить с сохранённых страниц)}
        {--adopt : Записать ключ первой копии заказам, у которых локально нет ключа}
        {--delete : Удалить найденные дубли в UNAS}';

    protected $description = 'Находит (и по --delete удаляет) дубли импортированных заказов в UNAS';

    private const PAGE = 500;

    public function handle(UnasApiClient $client): int
    {
        $dir = storage_path('app/order-audit');
        $file = "{$dir}/orders.json";
        File::ensureDirectoryExists($dir);

        $state = ! $this->option('fresh') && File::exists($file) ? json_decode(File::get($file), true) : null;

        if ($state === null) {
            if (! $this->option('since')) {
                $this->error('Укажите --since.');

                return self::FAILURE;
            }

            $state = ['since' => strtotime($this->option('since').' UTC'), 'done' => false, 'orders' => []];
        }

        while (! $state['done']) {
            $start = count($state['orders']);

            try {
                $page = $client->listOrdersModifiedSince($state['since'], $start, self::PAGE);
            } catch (UnasRateLimitException $exception) {
                $this->line(now()->format('H:i').": лимит, ждём {$exception->retryAfter} с (скачано {$start})");
                sleep($exception->retryAfter + 5);

                continue;
            }

            array_push($state['orders'], ...$page);
            $state['done'] = count($page) < self::PAGE;
            File::put($file, json_encode($state));
            $this->line(now()->format('H:i').': скачано '.count($state['orders']));
        }

        return $this->analyze($client, $state['orders'], $dir);
    }

    /**
     * @param  list<array{key: string, email: string, sum: float, date: string, modified: string, legacy_id: ?int}>  $orders
     */
    private function analyze(UnasApiClient $client, array $orders, string $dir): int
    {
        $short = fn (string $key): string => preg_replace('~^\d+-~', '', $key);
        $local = Order::query()->whereNotNull('legacy_id')->get(['id', 'legacy_id', 'unas_key', 'email', 'total_gross'])->keyBy('legacy_id');
        $byLegacy = collect($orders)->whereNotNull('legacy_id')->groupBy('legacy_id');
        $duplicates = [];
        $adopt = [];
        $mismatch = [];

        foreach ($byLegacy as $legacyId => $copies) {
            $order = $local->get($legacyId);
            $copies = $copies->sortBy(fn (array $copy): int => (int) $short($copy['key']))->values();

            if ($order === null) {
                $mismatch[] = [$legacyId, $copies->pluck('key')->implode(' '), 'nincs helyi rendelés'];

                continue;
            }

            $primary = $order->unas_key !== null
                ? $copies->first(fn (array $copy): bool => $short($copy['key']) === $short($order->unas_key))
                : $copies->first();

            if ($primary === null) {
                $mismatch[] = [$legacyId, $copies->pluck('key')->implode(' '), "helyi kulcs {$order->unas_key} nincs a listában"];

                continue;
            }

            if ($order->unas_key === null) {
                $adopt[$order->id] = $primary['key'];
            }

            foreach ($copies as $copy) {
                if ($copy['key'] !== $primary['key']) {
                    $duplicates[] = [$copy['key'], $legacyId, $order->id, $primary['key'], $copy['email'], $copy['sum'], (float) $order->total_gross];
                }
            }
        }

        $this->writeCsv("{$dir}/duplikatumok.csv", ['UNAS kulcs (duplikátum)', 'Régi rendelés #', 'Helyi ID', 'Megtartott UNAS kulcs', 'E-mail', 'UNAS összeg', 'Helyi összeg'], $duplicates);
        $this->writeCsv("{$dir}/elteresek.csv", ['Régi rendelés #', 'UNAS kulcsok', 'Megjegyzés'], $mismatch);

        $this->table(['', 'Darab'], [
            ['UNAS rendelés a listában', count($orders)],
            ['…ebből régi azonosító nélkül', collect($orders)->whereNull('legacy_id')->count()],
            ['Régi rendelés (egyedi)', $byLegacy->count()],
            ['Duplikátum', count($duplicates)],
            ['Helyben kulcs nélküli, UNAS-ban megvan', count($adopt)],
            ['Eltérés (kézi ellenőrzés)', count($mismatch)],
        ]);
        $this->line("CSV: {$dir}");

        if ($this->option('adopt')) {
            foreach ($adopt as $orderId => $key) {
                Order::query()->whereKey($orderId)->update([
                    'unas_key' => $short($key),
                    'unas_status' => Order::UNAS_UPLOADED,
                    'unas_error' => null,
                    'unas_uploaded_at' => now(),
                ]);
            }

            $this->info('Kulcs rögzítve: '.count($adopt));
        }

        if ($this->option('delete') && $duplicates !== []) {
            if ($mismatch !== []) {
                $this->error('Vannak eltérések — törlés előtt ellenőrizze az elteresek.csv fájlt.');

                return self::FAILURE;
            }

            $this->deleteDuplicates($client, array_column($duplicates, 0), $dir);
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $keys
     */
    private function deleteDuplicates(UnasApiClient $client, array $keys, string $dir): void
    {
        $doneFile = "{$dir}/torolve.json";
        $done = File::exists($doneFile) ? json_decode(File::get($doneFile), true) : [];
        $errors = [];

        foreach (array_chunk(array_values(array_diff($keys, array_keys($done))), 50) as $chunk) {
            while (true) {
                try {
                    $results = $client->deleteOrders($chunk);

                    break;
                } catch (UnasRateLimitException $exception) {
                    $this->line(now()->format('H:i').": лимит, ждём {$exception->retryAfter} с");
                    sleep($exception->retryAfter + 5);
                }
            }

            foreach ($results as $key => $error) {
                $error === null ? $done[$key] = true : $errors[$key] = $error;
            }

            File::put($doneFile, json_encode($done));
            $this->line(now()->format('H:i').': törölve '.count($done).' / '.count($keys));
        }

        foreach (array_slice($errors, 0, 20, true) as $key => $error) {
            $this->warn("{$key}: {$error}");
        }

        $this->info('Törölve: '.count($done).', hiba: '.count($errors));
    }

    /**
     * @param  list<string>  $header
     * @param  list<array<int, mixed>>  $rows
     */
    private function writeCsv(string $path, array $header, array $rows): void
    {
        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $header, ';');

        foreach ($rows as $row) {
            fputcsv($handle, $row, ';');
        }

        fclose($handle);
    }
}
