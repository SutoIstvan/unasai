<?php

namespace App\Services;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductParameter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class UnasProductUploadService
{
    private const MAX_PRODUCTS_PER_UPLOAD = 100;

    /**
     * @var array<int, int>
     */
    private array $categoryIdCache = [];

    public function __construct(
        private readonly UnasApiClient $client,
        private readonly UnasRemoteProductIndex $remoteIndex,
    ) {}

    /**
     * @param  Collection<int, Product>  $selectedProducts
     * @return array{created: int, updated: int, failed: int, warnings: array<int, string>, errors: array<int, string>, uploaded_skus: array<int, string>, sku_errors: array<string, string>, image_hashes?: array<string, string>}
     *
     * @throws UnasRateLimitException если исчерпан локальный лимит — задачу можно безопасно повторить целиком
     */
    public function upload(Collection $selectedProducts): array
    {
        $result = [
            'created' => 0,
            'updated' => 0,
            'failed' => 0,
            'warnings' => [],
            'errors' => [],
            'uploaded_skus' => [],
            'sku_errors' => [],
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
                $result['sku_errors'][(string) $product->cikkszam] = $exception->getMessage();
            }
        }

        if ($prepared === []) {
            return $result;
        }

        foreach ($prepared as $sku => $payload) {
            try {
                $categoryId = $this->resolveCategory($payload['local_category']);
            } catch (InvalidArgumentException $exception) {
                // Ошибка категории касается только этого товара, остальные отправляем
                $result['failed']++;
                $result['errors'][] = "{$sku}: {$exception->getMessage()}";
                $result['sku_errors'][$sku] = $exception->getMessage();
                unset($prepared[$sku]);

                continue;
            }

            $payload['categories'] = [[
                'type' => 'base',
                'id' => $categoryId,
            ]];
            unset($payload['local_category']);
            $prepared[$sku] = $payload;
        }

        if ($prepared === []) {
            return $result;
        }

        $skusToCheck = array_values(array_unique([
            ...array_keys($prepared),
            ...$relatedSkus,
        ]));
        // Не вызываем getProduct на каждую пачку — берём из кэшированного индекса всех товаров UNAS
        $remoteProducts = $this->remoteIndex->find($skusToCheck);
        $selectedSkus = array_fill_keys(array_keys($prepared), true);
        $requests = [];
        $actionsBySku = [];
        $stockQuantities = [];
        $imageHashes = [];

        foreach ($prepared as $sku => $payload) {
            $payload['additional_products'] = array_values(array_filter(
                array_map(
                    function (array $relatedProduct) use ($remoteProducts): array {
                        // ID 0 = товар есть, но ID неизвестен — UNAS найдёт его по артикулу
                        if (($remoteProducts[$relatedProduct['sku']] ?? 0) > 0) {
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

            if (isset($payload['stock_qty'])) {
                $stockQuantities[$sku] = $payload['stock_qty'];
            }
            unset($payload['stock_qty']);

            if (isset($payload['images'])) {
                $imageHashes[$sku] = $payload['images']['hash'];
                unset($payload['images']['hash']);
            }

            $existingId = $remoteProducts[$sku] ?? null;
            $payload['action'] = $existingId === null ? 'add' : 'modify';

            if ($existingId !== null && $existingId > 0) {
                $payload['id'] = $existingId;
            }

            $requests[] = $payload;
            $actionsBySku[$sku] = $payload['action'];
        }

        $responses = $this->client->setProducts($requests);
        $uploadedSkus = [];

        foreach ($actionsBySku as $sku => $action) {
            $response = $responses[$sku] ?? null;

            if ($response === null) {
                $result['failed']++;
                $result['errors'][] = "{$sku}: UNAS не вернул результат обработки.";
                $result['sku_errors'][$sku] = 'UNAS не вернул результат обработки.';

                continue;
            }

            if ($response['status'] !== 'ok') {
                $message = $response['error'] ?? 'UNAS сообщил об ошибке.';
                $result['failed']++;
                $result['errors'][] = "{$sku}: {$message}";
                $result['sku_errors'][$sku] = $message;

                continue;
            }

            $result[$action === 'add' ? 'created' : 'updated']++;
            $uploadedSkus[$sku] = true;
        }

        $result['uploaded_skus'] = array_map('strval', array_keys($uploadedSkus));
        $result['image_hashes'] = array_intersect_key($imageHashes, $uploadedSkus);

        // Созданные товары добавляем в индекс, чтобы следующие пачки делали modify и ставили связи
        $this->remoteIndex->remember(array_map('strval', array_keys(array_filter(
            array_intersect_key($actionsBySku, $uploadedSkus),
            fn (string $action): bool => $action === 'add',
        ))));

        $this->uploadStocks(array_intersect_key($stockQuantities, $uploadedSkus), $result);

        return $result;
    }

    /**
     * Ошибки остатков не отменяют загрузку товара — они попадают в предупреждения.
     *
     * @param  array<string, string>  $quantities
     * @param  array{warnings: array<int, string>}  $result
     */
    private function uploadStocks(array $quantities, array &$result): void
    {
        if ($quantities === []) {
            return;
        }

        try {
            $responses = $this->client->setStocks($quantities);
        } catch (UnasRateLimitException $exception) {
            // setStock не отправлялся — пусть задача повторится целиком (setProduct с modify идемпотентен)
            throw $exception;
        } catch (UnasApiException $exception) {
            $result['warnings'][] = 'Остатки не отправлены: '.$exception->getMessage();

            return;
        }

        foreach (array_keys($quantities) as $sku) {
            $response = $responses[$sku] ?? null;

            if ($response === null || $response['status'] !== 'ok') {
                $result['warnings'][] = "{$sku}: остаток не обновлён — ".($response['error'] ?? 'UNAS не вернул результат.');
            }
        }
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

        if ($product->keszlet !== null) {
            // Включаем учёт склада; при нулевом остатке товар нельзя купить.
            // Само количество отправляется отдельно через setStock после setProduct.
            $payload['stocks'] = ['active' => '1', 'empty' => '0'];
            $payload['stock_qty'] = $this->formatAmount(max(0.0, (float) $product->keszlet));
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

            // Уже проверена недавно (в этой или другой задаче очереди) — не тратим вызовы getCategory
            $verifiedKey = 'unas-category-verified:'.$localCategory->getKey();
            $verifiedId = Cache::get($verifiedKey);

            if ($verifiedId !== null && (string) $verifiedId === trim((string) $localCategory->unas_id)) {
                $parentUnasId = (int) $verifiedId;
                $this->categoryIdCache[(int) $localCategory->getKey()] = $parentUnasId;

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
                        $this->categoryImageUrl($localCategory->image_url),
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
            Cache::put($verifiedKey, $unasId, now()->addHours(6));
        }

        if ($parentUnasId === 0) {
            throw new InvalidArgumentException('Служебную категорию «Categories» нельзя назначить товару.');
        }

        return $parentUnasId;
    }

    /**
     * Картинка для категории, которую создаёт загрузка товаров. Неподходящий URL не мешает загрузке товара —
     * категория просто создаётся без картинки (как и раньше).
     */
    private function categoryImageUrl(?string $url): ?string
    {
        $url = UnasCategoryUploadService::encodeUrl((string) $url);

        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false
            || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https'
            || ! $this->isAllowedImageHost(strtolower((string) parse_url($url, PHP_URL_HOST)), config('services.unas.image_hosts', []))) {
            return null;
        }

        return $url;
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
        // В CSV ALT-тексты идут через "|" — по одному на каждое изображение
        $alts = collect(explode('|', (string) $product->kep_alt_title))
            ->map(fn (string $alt): string => trim($alt))
            ->filter()
            ->values();
        $altFor = fn (int $index): string => $this->limitAlt(
            $alts->get($index) ?? $alts->first() ?? (string) $product->termek_nev
        );

        $images = [[
            'type' => 'base',
            'filename' => $defaultFilename,
            'alt' => $altFor(0),
            'image_import' => [['url' => $usableUrls[0]]],
        ]];

        $usedFilenames = [strtolower($defaultFilename) => true];

        foreach (array_slice($usableUrls, 1) as $index => $url) {
            // После транслитерации имена могут совпасть ("kép-1" и "kep-1") — делаем уникальными
            $filename = $baseFilename = $this->filenameFromUrl($url);

            for ($suffix = 2; isset($usedFilenames[strtolower($filename)]); $suffix++) {
                $filename = "{$baseFilename}-{$suffix}";
            }

            $usedFilenames[strtolower($filename)] = true;
            $images[] = [
                'type' => 'alt',
                'id' => (string) ($index + 1),
                'filename' => $filename,
                'alt' => $altFor($index + 1),
                'image_import' => [['url' => $url]],
            ];
        }

        $payload = [
            'default_filename' => $defaultFilename,
            'default_alt' => $altFor(0),
            'images' => $images,
            'hash' => self::imagesHash($usableUrls),
        ];

        // Картинки изменились (или неизвестно, что сейчас в UNAS) — просим UNAS скачать их заново
        if ($product->unas_images_hash !== $payload['hash']) {
            $payload['version'] = (string) now()->timestamp;
        }

        return $payload;
    }

    /**
     * @param  array<int, string>  $urls
     */
    public static function imagesHash(array $urls): string
    {
        return md5(implode('|', $urls));
    }

    /**
     * UNAS отклоняет товар, если ALT длиннее 200 символов.
     */
    private function limitAlt(string $alt): string
    {
        $alt = trim($alt);

        return mb_strlen($alt) > 200 ? rtrim(mb_substr($alt, 0, 200)) : $alt;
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
        $filename = pathinfo(basename(str_replace('\\', '/', rawurldecode($value))), PATHINFO_FILENAME);
        // UNAS принимает в Filename только латиницу, цифры, "-" и "_" ("vízszuro-…", "Névtelen-4", "foto_(1)" отклоняет)
        $filename = trim((string) preg_replace(
            ['~[^A-Za-z0-9_-]+~', '~-{2,}~'],
            ['-', '-'],
            \Illuminate\Support\Str::ascii($filename, 'hu'),
        ), '-_');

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
