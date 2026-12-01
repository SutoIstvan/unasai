<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductParameter;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

class UnasProductUploadService
{
    private const MAX_PRODUCTS_PER_UPLOAD = 100;

    /**
     * @var array<int, int>
     */
    private array $categoryIdCache = [];

    public function __construct(private readonly UnasApiClient $client) {}

    /**
     * @param  Collection<int, Product>  $selectedProducts
     * @return array{created: int, updated: int, failed: int, warnings: array<int, string>, errors: array<int, string>}
     */
    public function upload(Collection $selectedProducts): array
    {
        $result = [
            'created' => 0,
            'updated' => 0,
            'failed' => 0,
            'warnings' => [],
            'errors' => [],
        ];

        if ($selectedProducts->isEmpty()) {
            return $result;
        }

        if ($selectedProducts->count() > self::MAX_PRODUCTS_PER_UPLOAD) {
            $result['failed'] = $selectedProducts->count();
            $result['errors'][] = 'За один раз можно выбрать не более 100 товаров.';

            return $result;
        }

        $products = Product::query()
            ->with(['category', 'parameters'])
            ->whereKey($selectedProducts->modelKeys())
            ->get();
        $relatedCsvIds = $products
            ->flatMap(fn (Product $product): array => $this->relatedCsvIds($product))
            ->unique()
            ->values();
        $relatedProducts = $relatedCsvIds->isEmpty()
            ? new Collection
            : Product::query()
                ->whereIn('csv_id', $relatedCsvIds)
                ->get(['id', 'csv_id', 'cikkszam', 'termek_nev'])
                ->keyBy('csv_id');

        $prepared = [];
        $relatedSkus = [];

        foreach ($products as $product) {
            try {
                $payload = $this->prepareProduct($product, $relatedProducts, $result['warnings']);
                $prepared[$product->cikkszam] = $payload;

                foreach ($payload['additional_products'] ?? [] as $relatedProduct) {
                    $relatedSkus[] = $relatedProduct['sku'];
                }
            } catch (InvalidArgumentException $exception) {
                $result['failed']++;
                $result['errors'][] = "{$product->cikkszam}: {$exception->getMessage()}";
            }
        }

        if ($prepared === []) {
            return $result;
        }

        foreach ($prepared as $sku => $payload) {
            $payload['categories'] = [[
                'type' => 'base',
                'id' => $this->resolveCategory($payload['local_category']),
            ]];
            unset($payload['local_category']);
            $prepared[$sku] = $payload;
        }

        $skusToCheck = array_values(array_unique([
            ...array_keys($prepared),
            ...$relatedSkus,
        ]));
        $remoteProducts = $this->client->findProducts($skusToCheck);
        $selectedSkus = array_fill_keys(array_keys($prepared), true);
        $requests = [];
        $actionsBySku = [];

        foreach ($prepared as $sku => $payload) {
            $payload['additional_products'] = array_values(array_filter(
                array_map(
                    function (array $relatedProduct) use ($remoteProducts): array {
                        if (isset($remoteProducts[$relatedProduct['sku']])) {
                            $relatedProduct['id'] = $remoteProducts[$relatedProduct['sku']];
                        }

                        return $relatedProduct;
                    },
                    $payload['additional_products'] ?? [],
                ),
                function (array $relatedProduct) use ($selectedSkus, $remoteProducts, &$result, $sku): bool {
                    if (isset($selectedSkus[$relatedProduct['sku']]) || isset($remoteProducts[$relatedProduct['sku']])) {
                        return true;
                    }

                    $result['warnings'][] = "{$sku}: связь с {$relatedProduct['sku']} пропущена — товара пока нет в UNAS.";

                    return false;
                },
            ));

            $existingId = $remoteProducts[$sku] ?? null;
            $payload['action'] = $existingId === null ? 'add' : 'modify';

            if ($existingId !== null) {
                $payload['id'] = $existingId;
            }

            $requests[] = $payload;
            $actionsBySku[$sku] = $payload['action'];
        }

        $responses = $this->client->setProducts($requests);

        foreach ($actionsBySku as $sku => $action) {
            $response = $responses[$sku] ?? null;

            if ($response === null) {
                $result['failed']++;
                $result['errors'][] = "{$sku}: UNAS не вернул результат обработки.";

                continue;
            }

            if ($response['status'] !== 'ok') {
                $result['failed']++;
                $result['errors'][] = "{$sku}: ".($response['error'] ?? 'UNAS сообщил об ошибке.');

                continue;
            }

            $result[$action === 'add' ? 'created' : 'updated']++;
        }

        return $result;
    }

    /**
     * @param  Collection<int|string, Product>  $relatedProducts
     * @param  array<int, string>  $warnings
     * @return array<string, mixed>
     */
    private function prepareProduct(Product $product, Collection $relatedProducts, array &$warnings): array
    {
        $sku = trim((string) $product->cikkszam);

        if (! preg_match('/\A[a-zA-Z0-9_-]{1,50}\z/', $sku)) {
            throw new InvalidArgumentException('Артикул должен содержать только латинские буквы, цифры, дефис или подчёркивание (до 50 символов).');
        }

        if (blank($product->termek_nev)) {
            throw new InvalidArgumentException('Не заполнено название товара.');
        }

        $category = $product->category;

        if (! $category) {
            throw new InvalidArgumentException(
                'Выбранная категория отсутствует в локальном списке категорий.'
            );
        }

        $status = trim((string) $product->statusz);

        if ($status === '') {
            $status = '1';
        }

        if (! in_array($status, ['0', '1', '2', '3'], true)) {
            throw new InvalidArgumentException('Статус должен быть одним из значений UNAS: 0, 1, 2 или 3.');
        }

        $prices = $this->prices($product);

        if ((float) $prices['price'][0]['gross'] === 0.0 && in_array($status, ['1', '2'], true)) {
            $status = '3';
            $warnings[] = "{$sku}: нулевая цена — установлен статус «активен, не продаётся».";
        }

        $payload = [
            'sku' => $sku,
            'name' => (string) $product->termek_nev,
            'statuses' => [['type' => 'base', 'value' => (int) $status]],
            'local_category' => $category,
            'prices' => $prices,
        ];

        if (filled($product->egyseg)) {
            $payload['unit'] = (string) $product->egyseg;
        }

        if (filled($product->min_menny)) {
            $payload['minimum_qty'] = (string) $product->min_menny;
        }

        if (filled($product->max_menny)) {
            $payload['maximum_qty'] = (string) $product->max_menny;
        }

        $parameters = $product->parameters
            ->filter(fn (ProductParameter $parameter): bool => filled($parameter->parameter_name)
                && filled($parameter->parameter_value))
            ->map(fn (ProductParameter $parameter): array => [
                'type' => match ($parameter->parameter_type) {
                    'number', 'num' => 'num',
                    'date' => 'date',
                    default => 'text',
                },
                'name' => $parameter->parameter_name,
                'value' => (string) $parameter->parameter_value,
            ])
            ->values()
            ->all();

        if ($parameters !== []) {
            $payload['params'] = $parameters;
        }

        $description = [];

        if (filled($product->rovid_leiras)) {
            $description['short'] = (string) $product->rovid_leiras;
        }

        if (filled($product->tulajdonsagok)) {
            $description['long'] = (string) $product->tulajdonsagok;
            $description['long_is_html'] = '1';
        }

        if ($description !== []) {
            $payload['description'] = $description;
        }

        $images = $this->images($product, $warnings);

        if ($images !== null) {
            $payload['images'] = $images;
        }

        $meta = [];

        foreach ([
            'title' => 'seo_title',
            'description' => 'seo_description',
            'keywords' => 'seo_keywords',
            'robots' => 'seo_robots',
        ] as $metaField => $productField) {
            if (filled($product->{$productField})) {
                $meta[$metaField] = (string) $product->{$productField};
            }
        }

        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        $additionalProducts = [];

        foreach ($this->relatedCsvIds($product) as $relatedCsvId) {
            if ($product->csv_id !== null && $relatedCsvId === (int) $product->csv_id) {
                continue;
            }

            $relatedProduct = $relatedProducts->get($relatedCsvId);

            if (! $relatedProduct) {
                $warnings[] = "{$sku}: связанный CSV ID {$relatedCsvId} отсутствует в базе Laravel.";

                continue;
            }

            $relatedSku = trim((string) $relatedProduct->cikkszam);

            if (! preg_match('/\A[a-zA-Z0-9_-]{1,50}\z/', $relatedSku)) {
                $warnings[] = "{$sku}: связанный CSV ID {$relatedCsvId} пропущен — некорректный артикул.";

                continue;
            }

            $additionalProducts[] = [
                'sku' => $relatedSku,
                'name' => (string) $relatedProduct->termek_nev,
            ];
        }

        if ($additionalProducts !== []) {
            $payload['additional_products'] = $additionalProducts;
        }

        return $payload;
    }

    private function resolveCategory(?Category $category): int
    {
        if (! $category) {
            throw new InvalidArgumentException('У товара не выбрана локальная категория.');
        }

        $localCategoryId = (int) $category->getKey();

        if (isset($this->categoryIdCache[$localCategoryId])) {
            return $this->categoryIdCache[$localCategoryId];
        }

        $categoryPath = [];
        $visited = [];
        $current = $category;

        while ($current) {
            $currentId = (int) $current->getKey();

            if (isset($visited[$currentId])) {
                throw new InvalidArgumentException('В локальном дереве категорий обнаружена циклическая связь.');
            }

            $visited[$currentId] = true;
            $categoryPath[] = $current;
            $current = $current->parent;
        }

        $parentUnasId = 0;

        foreach (array_reverse($categoryPath) as $localCategory) {
            $isCategoriesRoot = $localCategory->parent_id === null
                && mb_strtolower(trim($localCategory->name), 'UTF-8') === 'categories';

            if ($isCategoriesRoot) {
                $this->categoryIdCache[(int) $localCategory->getKey()] = 0;

                continue;
            }

            $unasId = filter_var($localCategory->unas_id, FILTER_VALIDATE_INT);
            $categoryExists = $unasId !== false && $unasId > 0;
            $remoteParentId = $categoryExists
                ? $this->client->categoryParentId($unasId)
                : null;

            if ($categoryExists && $remoteParentId === null) {
                $localCategory->unas_id = null;
                $localCategory->save();
                $unasId = null;
                $categoryExists = false;
            }

            if (! $categoryExists) {
                $unasId = $this->client->findCategory($localCategory->name, $parentUnasId);

                $categoryExists = $unasId !== null;

                if ($unasId === null) {
                    $unasId = $this->client->createCategory(
                        $localCategory->name,
                        $parentUnasId,
                        (bool) $localCategory->active,
                    );
                } else {
                    $remoteParentId = $this->client->categoryParentId($unasId);

                    if ($remoteParentId === null) {
                        throw new InvalidArgumentException(
                            "Категория «{$localCategory->name}» исчезла из UNAS во время сопоставления."
                        );
                    }
                }

                $localCategory->unas_id = (string) $unasId;
                $localCategory->save();
            }

            if ($categoryExists && $remoteParentId !== $parentUnasId) {
                $this->client->moveCategory($unasId, $parentUnasId);
            }

            $parentUnasId = $unasId;
            $this->categoryIdCache[(int) $localCategory->getKey()] = $unasId;
        }

        if ($parentUnasId === 0) {
            throw new InvalidArgumentException('Служебную категорию «Categories» нельзя назначить товару.');
        }

        return $parentUnasId;
    }

    /**
     * @return array{vat: string, price: array<int, array<string, string>>}
     */
    private function prices(Product $product): array
    {
        $vat = trim((string) config('services.unas.vat', '27%'));
        $vatRate = rtrim($vat, '%');

        if (! is_numeric($vatRate) || (float) $vatRate < 0) {
            throw new InvalidArgumentException('UNAS_VAT должен содержать корректную ставку, например 27%.');
        }

        $factor = 1 + ((float) $vatRate / 100);
        $net = $this->numericValue($product->netto_ar);
        $gross = $this->numericValue($product->brutto_ar);

        if ($net === null && $gross === null) {
            throw new InvalidArgumentException('Не заполнена обычная нетто- или брутто-цена.');
        }

        if ($net === 0.0 && $gross !== null && $gross > 0) {
            $net = null;
        }

        if ($gross === 0.0 && $net !== null && $net > 0) {
            $gross = null;
        }

        $net ??= round($gross / $factor, 2);
        $gross ??= round($net * $factor, 2);

        $prices = [[
            'type' => 'normal',
            'net' => $this->formatAmount($net),
            'gross' => $this->formatAmount($gross),
        ]];

        $saleNet = $this->numericValue($product->akcios_netto_ar);
        $saleGross = $this->numericValue($product->akcios_brutto_ar);

        if ($saleNet === 0.0 && $saleGross !== null && $saleGross > 0) {
            $saleNet = null;
        }

        if ($saleGross === 0.0 && $saleNet !== null && $saleNet > 0) {
            $saleGross = null;
        }

        if (($saleNet !== null && $saleNet > 0) || ($saleGross !== null && $saleGross > 0)) {
            $saleNet ??= round($saleGross / $factor, 2);
            $saleGross ??= round($saleNet * $factor, 2);

            $salePrice = [
                'type' => 'sale',
                'net' => $this->formatAmount($saleNet),
                'gross' => $this->formatAmount($saleGross),
            ];

            if ($product->akcio_kezdet) {
                $salePrice['start'] = $product->akcio_kezdet->format('Y.m.d');
            }

            if ($product->akcio_lejarat) {
                $salePrice['end'] = $product->akcio_lejarat->format('Y.m.d');
            }

            $prices[] = $salePrice;
        }

        return [
            'vat' => $vat,
            'price' => $prices,
        ];
    }

    /**
     * @param  array<int, string>  $warnings
     * @return array<string, mixed>|null
     */
    private function images(Product $product, array &$warnings): ?array
    {
        $urls = collect(explode('|', (string) $product->kep_link))
            ->map(fn (string $url): string => trim($url))
            ->filter()
            ->unique()
            ->values();

        if ($urls->isEmpty()) {
            return null;
        }

        $allowedHosts = config('services.unas.image_hosts', []);
        $usableUrls = [];

        foreach ($urls as $url) {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));

            if ($scheme !== 'https' || ! $this->isAllowedImageHost($host, $allowedHosts)) {
                $warnings[] = "{$product->cikkszam}: изображение пропущено — разрешены только HTTPS-адреса настроенных доменов.";

                continue;
            }

            $usableUrls[] = $url;
        }

        if ($usableUrls === []) {
            return null;
        }

        $usableUrls = array_slice($usableUrls, 0, 10);
        $firstFilename = $this->filenameFromUrl($usableUrls[0]);
        $defaultFilename = filled($product->kep_filenev)
            ? $this->filenameFromValue((string) $product->kep_filenev)
            : $firstFilename;
        $alt = filled($product->kep_alt_title)
            ? (string) $product->kep_alt_title
            : (string) $product->termek_nev;
        $images = [[
            'type' => 'base',
            'filename' => $defaultFilename,
            'alt' => $alt,
            'image_import' => [['url' => $usableUrls[0]]],
        ]];

        foreach (array_slice($usableUrls, 1) as $index => $url) {
            $images[] = [
                'type' => 'alt',
                'id' => (string) ($index + 1),
                'filename' => $this->filenameFromUrl($url),
                'alt' => $alt,
                'image_import' => [['url' => $url]],
            ];
        }

        return [
            'default_filename' => $defaultFilename,
            'default_alt' => $alt,
            'images' => $images,
        ];
    }

    private function isAllowedImageHost(string $host, array $allowedHosts): bool
    {
        foreach ($allowedHosts as $allowedHost) {
            $allowedHost = strtolower(trim((string) $allowedHost));

            if ($allowedHost !== '' && ($host === $allowedHost || str_ends_with($host, ".{$allowedHost}"))) {
                return true;
            }
        }

        return false;
    }

    private function filenameFromUrl(string $url): string
    {
        return $this->filenameFromValue((string) basename((string) parse_url($url, PHP_URL_PATH)));
    }

    private function filenameFromValue(string $value): string
    {
        $filename = pathinfo(basename(str_replace('\\', '/', $value)), PATHINFO_FILENAME);

        if ($filename === '') {
            throw new InvalidArgumentException('Не удалось определить имя файла изображения.');
        }

        return $filename;
    }

    /**
     * @return array<int, int>
     */
    private function relatedCsvIds(Product $product): array
    {
        return collect($product->additional_products ?? [])
            ->map(fn (mixed $csvId): int => (int) $csvId)
            ->filter(fn (int $csvId): bool => $csvId > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function numericValue(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            throw new InvalidArgumentException('В цене указано нечисловое значение.');
        }

        $number = (float) $value;

        if ($number < 0) {
            throw new InvalidArgumentException('Цена не может быть отрицательной.');
        }

        return $number;
    }

    private function formatAmount(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 4, '.', ''), '0'), '.');
    }
}
