<?php

namespace App\Services;

use App\Exceptions\UnasRateLimitException;
use App\Jobs\UploadProductFilesToUnas;
use App\Models\Product;
use App\Models\ProductFile;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

class ProductFileService
{
    public const HEADING = '<p><strong>Csatolmányok</strong></p>';

    public const DEFAULT_SOURCE_BASE_URL = 'https://www.florapack.hu/files/products/files';

    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * Импорт CSV (id, product_id, filename, title) в product_files.
     *
     * @return array{rows: int, created: int, updated: int}
     */
    public function importCsv(string $path, string $sourceBaseUrl = self::DEFAULT_SOURCE_BASE_URL): array
    {
        $handle = @fopen($path, 'r');

        if ($handle === false) {
            throw new RuntimeException("A fájl nem olvasható: {$path}");
        }

        $sourceBaseUrl = rtrim($sourceBaseUrl, '/');
        $rows = $created = $updated = 0;

        try {
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                if (count($row) < 3 || ! ctype_digit(trim($row[1]))) {
                    continue; // fejléc vagy hibás sor
                }

                $filename = trim($row[2]);

                if ($filename === '') {
                    continue;
                }

                $legacyId = ctype_digit(trim($row[0])) ? (int) trim($row[0]) : null;
                $productCsvId = (int) trim($row[1]);
                $title = trim((string) preg_replace('/\s+/u', ' ', $row[3] ?? ''));

                $attributes = [
                    'csv_product_id' => $productCsvId,
                    'filename' => $filename,
                    'title' => $title !== '' ? $title : null,
                    'source_url' => $sourceBaseUrl.'/'.$productCsvId.'/'.rawurlencode($filename),
                ];

                $file = $legacyId !== null
                    ? ProductFile::firstOrNew(['legacy_id' => $legacyId])
                    : ProductFile::firstOrNew(['csv_product_id' => $productCsvId, 'filename' => $filename]);

                $file->fill($attributes);
                $file->exists ? $updated++ : $created++;
                $file->save();
                $rows++;
            }
        } finally {
            fclose($handle);
        }

        return compact('rows', 'created', 'updated');
    }

    /**
     * Пересобирает блок "Csatolmányok" в начале Tulajdonságok у товаров.
     *
     * @param  array<int, int>|null  $csvProductIds  null = все товары, у которых есть файлы
     * @return array{updated: int, missing: array<int, int>}
     */
    public function syncProductLinks(?array $csvProductIds = null): array
    {
        $query = ProductFile::query()->orderBy('legacy_id')->orderBy('id');

        if ($csvProductIds !== null) {
            $query->whereIn('csv_product_id', $csvProductIds);
        }

        $filesByProduct = $query->get()->groupBy('csv_product_id');
        $updated = 0;
        $missing = [];

        foreach ($filesByProduct as $csvId => $files) {
            $products = Product::where('csv_id', $csvId)->get();

            if ($products->isEmpty()) {
                $missing[] = (int) $csvId;

                continue;
            }

            foreach ($products as $product) {
                $current = (string) $product->tulajdonsagok;
                $new = $this->buildDescription($current, $files);

                if ($new !== $current) {
                    $product->tulajdonsagok = $new;
                    $product->saveQuietly();
                    $updated++;
                }
            }
        }

        return compact('updated', 'missing');
    }

    /**
     * @param  Collection<int, ProductFile>  $files
     */
    public function buildDescription(string $description, Collection $files): string
    {
        $rest = $this->stripAttachmentBlock($description);

        // Ссылки, которые уже есть в самом описании (вне нашего блока), не дублируем
        $links = $files
            ->unique(fn (ProductFile $file): string => $file->filename)
            ->reject(fn (ProductFile $file): bool => str_contains($rest, $file->source_url)
                || ($file->unas_url && str_contains($rest, $file->unas_url)))
            ->map(fn (ProductFile $file): string => '<p><a href="'.e($file->publicUrl()).'" target="_blank">'
                .e($file->title ?: $file->filename).'</a></p>')
            ->implode('');

        if ($links === '') {
            return $rest;
        }

        return self::HEADING.$links.($rest !== '' ? "\n".$rest : '');
    }

    public function stripAttachmentBlock(string $description): string
    {
        $pattern = '~^\s*<p>\s*<strong>\s*Csatolmányok\s*</strong>\s*</p>\s*(?:<p>\s*<a\b[^>]*>.*?</a>\s*</p>\s*)*~isu';

        return (string) preg_replace($pattern, '', $description, 1);
    }

    /**
     * Ставит загрузку в очередь: одна задача = один вызов setStorage (до storage_batch_size уникальных файлов).
     *
     * @param  array<int, int>  $ids
     * @return array{files: int, jobs: int}
     */
    public function dispatchUpload(array $ids): array
    {
        $batchSize = max(1, (int) config('services.unas.storage_batch_size', 20));

        $files = ProductFile::whereIn('id', $ids)
            ->where('upload_status', '!=', ProductFile::STATUS_UPLOADED)
            ->get(['id', 'filename']);

        ProductFile::whereIn('id', $files->pluck('id'))->update(['upload_status' => ProductFile::STATUS_QUEUED, 'error' => null]);

        $chunks = $files->groupBy('filename')->chunk($batchSize);

        foreach ($chunks as $chunk) {
            UploadProductFilesToUnas::dispatch($chunk->flatten()->pluck('id')->all());
        }

        return ['files' => $files->unique('filename')->count(), 'jobs' => $chunks->count()];
    }

    /**
     * Загружает файлы в Fájlkezelő UNAS. Одинаковые имена файлов загружаются один раз.
     *
     * @param  array<int, int>  $ids
     * @return array{uploaded: int, failed: int, errors: array<int, string>}
     */
    public function uploadToUnas(array $ids): array
    {
        $folder = trim((string) config('services.unas.storage_folder', 'csatolmanyok'), '/');
        $batchSize = max(1, (int) config('services.unas.storage_batch_size', 20));

        $files = ProductFile::whereIn('id', $ids)
            ->where('upload_status', '!=', ProductFile::STATUS_UPLOADED)
            ->get();

        // имя файла => исходный URL (берём первый)
        $byName = $files->groupBy('filename');
        $uploaded = $failed = 0;
        $errors = [];
        $okNames = [];

        foreach ($byName->keys()->chunk($batchSize) as $chunk) {
            $payload = $chunk->values()->map(fn (string $name): array => [
                'name' => $name,
                'url' => $byName[$name]->first()->source_url,
            ])->all();

            try {
                $results = $this->client->uploadStorageFiles($folder, $payload);
            } catch (UnasRateLimitException $exception) {
                throw $exception; // запрос не отправлялся — задача повторится позже
            } catch (Throwable $exception) {
                $results = array_fill(0, count($payload), ['status' => 'error', 'error' => $exception->getMessage()]);
            }

            foreach ($payload as $index => $item) {
                $result = $results[$index] ?? ['status' => 'error', 'error' => 'Нет ответа.'];

                if ($result['status'] === 'ok') {
                    $okNames[] = $item['name'];

                    continue;
                }

                $this->markFailed($item['name'], $ids, (string) $result['error']);
                $failed++;
                $errors[] = "{$item['name']}: {$result['error']}";
            }
        }

        if ($okNames !== []) {
            try {
                $storageUrls = $this->client->listStorageFiles($folder);
            } catch (UnasRateLimitException $exception) {
                throw $exception; // повтор загрузит файлы заново (перезапись) и получит URL
            } catch (Throwable $exception) {
                $storageUrls = [];
                $errors[] = 'getStorage: '.$exception->getMessage();
            }

            foreach ($okNames as $name) {
                $url = $storageUrls[$name] ?? null;

                if ($url === null) {
                    $this->markFailed($name, $ids, 'Файл загружен, но не найден в getStorage.');
                    $failed++;
                    $errors[] = "{$name}: не найден в getStorage";

                    continue;
                }

                // Обновляем все строки с этим именем файла, не только выбранные
                ProductFile::where('filename', $name)->update([
                    'unas_url' => $url,
                    'upload_status' => ProductFile::STATUS_UPLOADED,
                    'error' => null,
                    'uploaded_at' => now(),
                ]);
                $uploaded++;
            }

            $csvIds = ProductFile::whereIn('filename', $okNames)->distinct()->pluck('csv_product_id')->all();
            $this->syncProductLinks($csvIds);
        }

        return compact('uploaded', 'failed', 'errors');
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function markFailed(string $filename, array $ids, string $error): void
    {
        ProductFile::whereIn('id', $ids)->where('filename', $filename)->update([
            'upload_status' => ProductFile::STATUS_ERROR,
            'error' => mb_substr($error, 0, 2000),
        ]);
    }
}
