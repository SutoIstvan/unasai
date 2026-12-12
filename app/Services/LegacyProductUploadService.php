<?php

namespace App\Services;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use App\Jobs\UploadLegacyProductsToUnas;
use App\Models\LegacyCategory;
use App\Models\LegacyLabel;
use App\Models\LegacyLink;
use App\Models\LegacyProduct;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Загрузка товаров старого шопа в UNAS (setProduct).
 *
 * Режимы:
 *  - full      — товар целиком (категории, цены со скидкой, описания, картинки, параметры, SEO) + остаток (setStock);
 *  - relations — только сопутствующие товары (второй проход, когда все товары уже есть в UNAS);
 *  - description — только описания (после изменения таблицы ссылок legacy_links), лишь у изменившихся.
 */
class LegacyProductUploadService
{
    public const MODE_FULL = 'full';

    public const MODE_RELATIONS = 'relations';

    public const MODE_DESCRIPTION = 'description';

    /** @var Collection<int, LegacyLabel>|null стикеры-правила (кэш на время задачи) */
    private ?Collection $ruleLabels = null;

    /** Параметры, которые есть у каждого товара (помимо характеристик старого шопа). */
    public const PARAM_MANUFACTURER = 'Gyártó';

    public const PARAM_AVAILABILITY = 'Elérhetőség';

    /** @var array<string, int> имя параметра => ID в UNAS (на время задачи) */
    private array $parameterIds = [];

    /** @var array<string, int>|null старые пути прикреплённых документов, которых нет и на старом сайте (404) */
    private ?array $missingFiles = null;

    public function __construct(
        private readonly UnasApiClient $client,
        private readonly UnasProductParameterRegistry $parameters,
        private readonly LegacyLinkRewriter $links,
    ) {}

    /**
     * Все имена параметров, которые понадобятся товарам.
     *
     * @param  iterable<LegacyProduct>  $products
     * @return array<int, string>
     */
    public static function parameterNames(iterable $products): array
    {
        $names = [self::PARAM_MANUFACTURER, self::PARAM_AVAILABILITY];

        foreach ($products as $product) {
            foreach ($product->params ?? [] as $param) {
                $names[] = $param['name'];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  Builder<LegacyProduct>|array<int, int>  $products
     * @return array{products: int, jobs: int}
     */
    public function dispatch(Builder|array $products, string $mode = self::MODE_FULL): array
    {
        $query = $products instanceof Builder ? $products : LegacyProduct::query()->whereKey($products);
        $query = (clone $query)->where(fn (Builder $q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', LegacyProduct::UNAS_QUEUED));

        if ($mode === self::MODE_RELATIONS) {
            $query->whereNotNull('unas_id')->has('relatedProducts');
        }

        $ids = $mode === self::MODE_DESCRIPTION
            ? $this->changedDescriptionIds($query->whereNotNull('unas_id'))
            : $query->orderBy('id')->pluck('id');

        if ($ids->isEmpty()) {
            return ['products' => 0, 'jobs' => 0];
        }

        if ($mode === self::MODE_FULL) {
            // Недостающие параметры создаём сразу (один запрос), чтобы пачки не делали это параллельно.
            // Ошибка не критична: задачи сами вызовут ensure() для своих товаров.
            try {
                $this->parameters->ensure(self::parameterNames(LegacyProduct::query()->whereKey($ids)->get(['id', 'params'])));
            } catch (UnasApiException) {
            }

            foreach ($ids->chunk(1000) as $chunk) {
                LegacyProduct::query()->whereKey($chunk)->update(['unas_status' => LegacyProduct::UNAS_QUEUED, 'unas_error' => null]);
            }
        }

        $chunks = $ids->chunk(min(99, max(1, (int) config('services.unas.product_batch_size', 50))));

        foreach ($chunks as $chunk) {
            UploadLegacyProductsToUnas::dispatch($chunk->values()->all(), $mode);
        }

        return ['products' => $ids->count(), 'jobs' => $chunks->count()];
    }

    /**
     * @param  Collection<int, LegacyProduct>  $products
     * @return array<int, array{id: ?int, status: string, error: ?string}> product.id => результат
     */
    public function upload(Collection $products, string $mode): array
    {
        $products->loadMissing(match ($mode) {
            self::MODE_FULL => ['manufacturer', 'categories', 'stickers'],
            self::MODE_RELATIONS => ['relatedProducts'],
            default => [],
        });
        $results = [];

        if ($mode === self::MODE_FULL) {
            $this->parameterIds = $this->parameters->ensure(self::parameterNames($products));
        }
        $payloads = [];

        foreach ($products->values() as $product) {
            $payload = match ($mode) {
                self::MODE_FULL => $this->fullPayload($product, $error),
                self::MODE_DESCRIPTION => $this->descriptionPayload($product),
                default => $this->relationsPayload($product),
            };

            if ($payload === null) {
                $results[$product->id] = ['id' => null, 'status' => 'error', 'error' => $error ?? 'Hiányzó adatok.'];

                continue;
            }

            $payloads[$product->id] = $payload;
        }

        // Картинки: импорт по URL UNAS выполняет по своему расписанию (с задержкой, результат не виден),
        // переданные в base64 появляются сразу. По умолчанию скачиваем сами и отправляем Encoded;
        // UNAS_PRODUCT_IMAGE_IMPORT=url — как во вкладке CSV-товаров (UNAS сам скачает по ссылке).
        $imageProblems = $mode === self::MODE_FULL && config('services.unas.product_image_import', 'encoded') === 'encoded'
            ? $this->embedImages($payloads)
            : [];

        $retry = [];

        foreach ($this->send($payloads) as $productId => $result) {
            // Товар уже есть в UNAS (например, загружен ранее) — обновляем по артикулу
            if ($result['status'] !== 'ok' && $payloads[$productId]['Action'] === 'add' && preg_match('~exist|létez|already|foglalt~iu', (string) $result['error'])) {
                $retry[$productId] = ['Action' => 'modify'] + $payloads[$productId];

                continue;
            }

            $results[$productId] = $result;
        }

        foreach ($this->send($retry) as $productId => $result) {
            $results[$productId] = $result;
        }

        foreach ($imageProblems as $productId => $problem) {
            if (($results[$productId]['status'] ?? null) === 'ok') {
                $results[$productId]['error'] = $problem;
                $results[$productId]['images_failed'] = true; // хэш не сохраняем — картинки отправятся снова
            }
        }

        if ($mode === self::MODE_FULL) {
            $this->uploadStocks($products, $results);
        }

        return $results;
    }

    /**
     * Скачивает картинки всех товаров пачки (параллельно) и заменяет Import/Url на Import/Encoded.
     * Картинку, которую не удалось скачать, убираем из запроса.
     *
     * @param  array<int, array<string, mixed>>  $payloads  product.id => payload (меняется по ссылке)
     * @return array<int, string> product.id => описание проблемы
     */
    private function embedImages(array &$payloads): array
    {
        $urls = [];

        foreach ($payloads as $payload) {
            foreach ($payload['Images']['Image'] ?? [] as $image) {
                $urls[$image['Import']['Url']] = true;
            }
        }

        if ($urls === []) {
            return [];
        }

        $urls = array_keys($urls);
        // Ограничиваем параллельность: сотни одновременных запросов старый сайт частично обрывает
        $responses = Http::pool(fn (Pool $pool): array => array_map(
            fn (string $url) => $pool->as($url)->timeout(60)->connectTimeout(15)->get($url),
            $urls,
        ), max(1, (int) config('services.unas.image_download_concurrency', 8)));

        $encoded = [];

        foreach ($urls as $url) {
            $response = $responses[$url] ?? null;

            if (! self::isImage($response)) {
                // Повторная попытка по одной
                try {
                    $response = Http::timeout(60)->connectTimeout(15)->retry(2, 1000, throw: false)->get($url);
                } catch (\Throwable) {
                    $response = null;
                }
            }

            if (self::isImage($response)) {
                $encoded[$url] = base64_encode($response->body());
            }
        }

        $problems = [];

        foreach ($payloads as $productId => &$payload) {
            if (empty($payload['Images']['Image'])) {
                continue;
            }

            $images = [];
            $failed = [];

            foreach ($payload['Images']['Image'] as $image) {
                $url = $image['Import']['Url'];

                if (! isset($encoded[$url])) {
                    $failed[] = basename((string) parse_url($url, PHP_URL_PATH));

                    continue;
                }

                $image['Import'] = ['Encoded' => $encoded[$url]];
                $images[] = $image;
            }

            if ($failed !== []) {
                $problems[$productId] = 'Kép nem tölthető le: '.implode(', ', $failed);
            }

            if ($images === []) {
                unset($payload['Images']);

                continue;
            }

            // Первая доступная картинка становится основной, дополнительные нумеруются заново
            foreach ($images as $index => &$image) {
                $image['Type'] = $index === 0 ? 'base' : 'alt';
                unset($image['Id']);

                if ($index > 0) {
                    $image['Id'] = (string) $index;
                }
            }
            unset($image);

            $payload['Images']['Image'] = $images;
            $payload['Images']['DefaultFilename'] = $images[0]['Filename'];
            $payload['Images']['DefaultAlt'] = $images[0]['Alt'] ?? null;
        }
        unset($payload);

        return $problems;
    }

    private static function isImage(mixed $response): bool
    {
        return $response instanceof Response
            && $response->successful()
            && str_starts_with((string) $response->header('Content-Type'), 'image/');
    }

    /**
     * @param  array<int, array<string, mixed>>  $payloads  product.id => payload
     * @return array<int, array{id: ?int, status: string, error: ?string}>
     */
    private function send(array $payloads): array
    {
        if ($payloads === []) {
            return [];
        }

        // Картинки в base64 делают запрос большим — делим пачку так, чтобы запрос был не больше ~N МБ
        $maxBytes = max(1, (int) config('services.unas.product_request_max_mb', 20)) * 1024 * 1024;
        $batches = [];
        $batch = [];
        $size = 0;

        foreach ($payloads as $productId => $payload) {
            $payloadSize = strlen((string) json_encode($payload));

            if ($batch !== [] && $size + $payloadSize > $maxBytes) {
                $batches[] = $batch;
                $batch = [];
                $size = 0;
            }

            $batch[$productId] = $payload;
            $size += $payloadSize;
        }

        $batches[] = $batch;
        $results = [];

        foreach ($batches as $batch) {
            $ids = array_keys($batch);
            $responses = $this->client->setProductsTree(array_values($batch));

            foreach ($ids as $index => $productId) {
                $results[$productId] = $responses[$index];
            }
        }

        return $results;
    }

    /**
     * Остатки — отдельным setStock. Ошибка остатков не отменяет загрузку товара (пишется в unas_error).
     *
     * @param  Collection<int, LegacyProduct>  $products
     * @param  array<int, array{id: ?int, status: string, error: ?string}>  $results
     */
    private function uploadStocks(Collection $products, array &$results): void
    {
        $quantities = [];

        foreach ($products as $product) {
            if (($results[$product->id]['status'] ?? null) === 'ok') {
                $quantities[$product->sku] = self::stockQuantity($product);
            }
        }

        if ($quantities === []) {
            return;
        }

        try {
            $responses = $this->client->setStocks($quantities);
        } catch (UnasRateLimitException $exception) {
            throw $exception; // задача повторится целиком: setProduct modify идемпотентен
        } catch (UnasApiException $exception) {
            foreach ($products as $product) {
                if (isset($quantities[$product->sku])) {
                    $results[$product->id]['error'] = 'Készlet nem frissült: '.$exception->getMessage();
                }
            }

            return;
        }

        foreach ($products as $product) {
            $response = $responses[$product->sku] ?? null;

            if (isset($quantities[$product->sku]) && ($response['status'] ?? 'error') !== 'ok') {
                $results[$product->id]['error'] = 'Készlet nem frissült: '.($response['error'] ?? 'nincs válasz');
            }
        }
    }

    /**
     * @return array<string, mixed>|null null — товар нельзя отправить ($error — причина)
     */
    public function fullPayload(LegacyProduct $product, ?string &$error = null): ?array
    {
        $categories = $this->categories($product);

        if ($categories === []) {
            $error = 'A termék fő kategóriája nincs feltöltve a UNAS-ba (előbb a kategóriákat töltsd fel).';

            return null;
        }

        $images = $this->images($product);

        return [
            'Action' => $product->unas_id ? 'modify' : 'add',
            'Id' => $product->unas_id,
            'Sku' => $product->sku,
            'Name' => $product->name,
            'Unit' => $product->unit,
            'Weight' => $product->weight !== null ? (float) $product->weight : null,
            'Point' => $product->reward > 0 ? $product->reward : null,
            'SefUrl' => $product->sef_url,
            'Statuses' => $this->availabilityNodes($product)['Statuses'],
            'Categories' => ['Category' => $categories],
            'Prices' => $this->prices($product),
            'Description' => $this->descriptions($product) + ['LongIsHtml' => '1'],
            'Params' => ['Param' => $this->params($product)],
            'Images' => $images,
            'Stickers' => ['Sticker' => $this->stickers($product)],
            'Meta' => [
                'Title' => $product->meta_title,
                'Description' => $product->meta_description,
                'Keywords' => $product->meta_keywords,
            ],
            'Stocks' => $this->availabilityNodes($product)['Stocks'],
        ];
    }

    /**
     * Статус товара и правило покупки при нулевом остатке — как на старом сайте.
     * Учёт склада включён; доступный товар можно купить и при нулевом остатке («megrendelésre»).
     * Нужна загруженная связь stickers (метка «Új» → статус 2).
     *
     * @return array{Statuses: array<string, mixed>, Stocks: array<string, mixed>}
     */
    public function availabilityNodes(LegacyProduct $product): array
    {
        return [
            'Statuses' => ['Status' => [['Type' => 'base', 'Value' => $this->status($product)]]],
            'Stocks' => ['Status' => ['Active' => '1', 'Empty' => $product->available ? '1' : '0']],
        ];
    }

    /** Покупается ли товар в UNAS в обычном состоянии (статус 1 или 2). Без учёта метки «Új». */
    public static function isBuyable(LegacyProduct $product): bool
    {
        return $product->published && $product->available && (float) $product->price_gross > 0;
    }

    /** Остаток для setStock: отрицательный остаток старого шопа отправляем как 0. */
    public static function stockQuantity(LegacyProduct $product): string
    {
        return (string) max(0, (float) $product->stock);
    }

    /**
     * Описания для UNAS: ссылки на старый сайт заменены по таблице legacy_links.
     *
     * @return array{Short: ?string, Long: ?string}
     */
    public function descriptions(LegacyProduct $product, bool $rewriteLinks = true): array
    {
        $short = $product->short_description;
        $long = $this->longDescription($product);

        return $rewriteLinks
            ? ['Short' => $this->links->prepare($short), 'Long' => $this->links->prepare($long)]
            : ['Short' => $short, 'Long' => $long];
    }

    public function descriptionHash(LegacyProduct $product, bool $rewriteLinks = true): string
    {
        return md5((string) json_encode($this->descriptions($product, $rewriteLinks)));
    }

    /**
     * @return array<string, mixed>
     */
    public function descriptionPayload(LegacyProduct $product): array
    {
        return [
            'Action' => 'modify',
            'Id' => $product->unas_id,
            'Sku' => $product->sku,
            'Description' => $this->descriptions($product) + ['LongIsHtml' => '1'],
        ];
    }

    /**
     * Товары, у которых описание после замены ссылок отличается от отправленного в UNAS.
     * Если хэш ещё не сохранён (товар загружен до появления таблицы ссылок), сравниваем с исходным описанием.
     *
     * @param  Builder<LegacyProduct>  $query
     * @return Collection<int, int>
     */
    private function changedDescriptionIds(Builder $query): Collection
    {
        $this->links->flush();
        $this->missingFiles = null;
        $ids = collect();

        $query->select(['id', 'legacy_id', 'unas_id', 'short_description', 'long_description', 'youtube_link', 'attachments', 'unas_description_hash'])
            ->chunkById(500, function (Collection $products) use ($ids): void {
                foreach ($products as $product) {
                    $hash = $this->descriptionHash($product);
                    $sent = $product->unas_description_hash ?? $this->descriptionHash($product, false);

                    if ($hash !== $sent) {
                        $ids->push($product->id);
                    } elseif ($product->unas_description_hash === null) {
                        $product->forceFill(['unas_description_hash' => $hash])->saveQuietly();
                    }
                }
            });

        return $ids;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function relationsPayload(LegacyProduct $product): ?array
    {
        $related = $product->relatedProducts
            ->filter(fn (LegacyProduct $related): bool => $related->unas_status === LegacyProduct::UNAS_UPLOADED)
            ->take(50)
            ->map(fn (LegacyProduct $related): array => array_filter([
                'Id' => $related->unas_id,
                'Sku' => $related->sku,
                'Name' => $related->name,
            ]))
            ->values()
            ->all();

        if ($related === []) {
            return null;
        }

        return [
            'Action' => 'modify',
            'Id' => $product->unas_id,
            'Sku' => $product->sku,
            // Тег именно AdditionalProduct: с <Product> UNAS отвечает ok, но ничего не сохраняет (проверено)
            'AdditionalProducts' => ['AdditionalProduct' => $related],
        ];
    }

    /**
     * Стикеры товара: привязанные метки + стикеры-правила («Akciós» на товарах с настоящей акцией).
     * Только включённые и уже созданные в UNAS; автоматические (условие UNAS) UNAS ставит сам.
     *
     * @return array<int, array{Id: int, Name: string}>
     */
    private function stickers(LegacyProduct $product): array
    {
        $this->ruleLabels ??= LegacyLabel::query()->where('auto_condition', LegacyLabel::LEGACY_ACTION)->get();

        return $product->stickers
            ->merge($this->ruleLabels)
            ->unique('id')
            ->filter(fn (LegacyLabel $label): bool => $label->enabled && $label->unas_id !== null && $label->appliesTo($product))
            ->map(fn (LegacyLabel $label): array => ['Id' => (int) $label->unas_id, 'Name' => $label->name])
            ->values()
            ->all();
    }

    /**
     * 0 — неактивен (не опубликован), 3 — активен, но не продаётся,
     * 2 — активен, новинка (метка «Új…» → автоматический стикер «Új»), 1 — активен.
     */
    private function status(LegacyProduct $product): int
    {
        if (! $product->published) {
            return 0;
        }

        if (! $product->available || (float) $product->price_gross <= 0) {
            return 3;
        }

        return $product->stickers->contains(fn (LegacyLabel $label): bool => $label->marksNew()) ? 2 : 1;
    }

    /**
     * @return array<int, array{Type: string, Id: int}>
     */
    private function categories(LegacyProduct $product): array
    {
        $result = [];
        $base = $product->baseCategory();

        if ($base?->unas_id === null) {
            return [];
        }

        $result[] = ['Type' => 'base', 'Id' => (int) $base->unas_id];

        foreach ($product->categories as $category) {
            /** @var LegacyCategory $category */
            if ($category->id !== $base->id && $category->unas_id !== null && $category->depth > 0) {
                $result[] = ['Type' => 'alt', 'Id' => (int) $category->unas_id];
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function prices(LegacyProduct $product): array
    {
        $vat = trim((string) config('services.unas.vat', '27%'));
        $factor = 1 + (float) rtrim($vat, '%') / 100;
        $gross = (float) $product->price_gross;
        $prices = [['Type' => 'normal', 'Net' => round($gross / $factor, 2), 'Gross' => $gross]];
        $sale = $product->salePriceGross();

        if ($sale !== null) {
            $prices[] = ['Type' => 'sale', 'Net' => round($sale / $factor, 2), 'Gross' => $sale];
        }

        return ['Vat' => $vat, 'Price' => $prices];
    }

    /**
     * @return array<int, array<string, int|string>>
     */
    private function params(LegacyProduct $product): array
    {
        $values = [];

        if ($product->manufacturer) {
            $values[self::PARAM_MANUFACTURER] = $product->manufacturer->name;
        }

        if ($product->stock_info) {
            $values[self::PARAM_AVAILABILITY] = $product->stock_info;
        }

        foreach ($product->params ?? [] as $param) {
            $values[$param['name']] ??= $param['value'];
        }

        $params = [];

        foreach ($values as $name => $value) {
            $params[] = array_filter([
                'Id' => $this->parameterIds[$name] ?? null, // параметр должен существовать в UNAS (см. UnasProductParameterRegistry)
                'Type' => 'text',
                'Name' => $name,
                'Value' => (string) $value,
            ], fn ($v): bool => $v !== null);
        }

        return $params;
    }

    private function longDescription(LegacyProduct $product): ?string
    {
        // Прикреплённые документы — в начало описания (кроме тех, которых нет и на старом сайте)
        $this->missingFiles ??= LegacyLink::query()
            ->where('type', LegacyLink::TYPE_FILE)
            ->where('file_status', LegacyLink::FILE_NOT_FOUND)
            ->where('old_url', 'like', '/files/products/files/%')
            ->pluck('old_url')
            ->flip()
            ->all();

        $html = ($attachments = $product->attachmentsHtml($this->missingFiles)) !== null
            ? $attachments.($product->long_description !== null ? "\n".$product->long_description : '')
            : $product->long_description;

        if ($product->youtube_link && preg_match('~(?:youtu\.be/|v=|embed/)([A-Za-z0-9_-]{11})~', $product->youtube_link, $match)) {
            $html .= "\n".'<p><iframe width="560" height="315" src="https://www.youtube.com/embed/'.$match[1].'" frameborder="0" allowfullscreen></iframe></p>';
        }

        return $html;
    }

    /**
     * До 10 картинок (1 основная + 9 дополнительных). Version — только если набор картинок изменился.
     *
     * @return array<string, mixed>|null
     */
    private function images(LegacyProduct $product): ?array
    {
        $list = array_slice($product->images ?? [], 0, 10);

        // Нет картинок или в UNAS уже этот же набор — не трогаем (картинки идут в base64, это дорого)
        if ($list === [] || $product->unas_images_hash === self::imagesHashFor($product)) {
            return null;
        }

        $used = [];
        $nodes = [];

        foreach ($list as $index => $image) {
            $filename = $base = $this->filename($image['url']) ?: Str::slug($product->sku);

            for ($i = 2; isset($used[strtolower($filename)]); $i++) {
                $filename = "{$base}-{$i}";
            }

            $used[strtolower($filename)] = true;
            $alt = mb_substr((string) ($image['alt'] ?? $product->name), 0, 200);

            $nodes[] = array_filter([
                'Type' => $index === 0 ? 'base' : 'alt',
                'Id' => $index === 0 ? null : (string) $index,
                'Filename' => $filename,
                'Alt' => $alt,
                'Import' => ['Url' => $image['url']],
            ]);
        }

        return [
            'DefaultFilename' => $nodes[0]['Filename'],
            'DefaultAlt' => $nodes[0]['Alt'] ?? null,
            'Version' => (string) now()->timestamp, // иначе UNAS не заменит уже существующие картинки
            'Image' => $nodes,
        ];
    }

    public static function imagesHashFor(LegacyProduct $product): ?string
    {
        $list = array_slice($product->images ?? [], 0, 10);

        return $list === [] ? null : UnasProductUploadService::imagesHash(array_column($list, 'url'));
    }

    /** UNAS принимает в Filename только латиницу, цифры, "-" и "_". */
    private function filename(string $url): string
    {
        $name = pathinfo(rawurldecode(basename((string) parse_url($url, PHP_URL_PATH))), PATHINFO_FILENAME);

        return trim((string) preg_replace(['~[^A-Za-z0-9_-]+~', '~-{2,}~'], ['-', '-'], Str::ascii($name, 'hu')), '-_');
    }
}
