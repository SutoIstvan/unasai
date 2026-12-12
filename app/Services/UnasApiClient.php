<?php

namespace App\Services;

use App\Exceptions\UnasApiException;
use App\Exceptions\UnasRateLimitException;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;

class UnasApiClient
{
    /** С какого размера пачки setCustomer UNAS считает вызов «массовым» (30/час на PREMIUM). */
    public const SET_CUSTOMER_MULTI_FROM = 100;

    private ?string $token = null;

    /** @var array<string, true> папки Fájlkezelő, которые точно существуют (create_folder не нужен) */
    private array $existingStorageFolders = [];

    /**
     * @param  array<int, string>  $skus
     * @return array<string, int>
     */
    public function findProducts(array $skus): array
    {
        if ($skus === []) {
            return [];
        }

        $xml = $this->buildDocument('Params', function (DOMDocument $document, DOMElement $root) use ($skus): void {
            $this->appendText($document, $root, 'Sku', implode(',', $skus));
        });

        $response = $this->parseResponse($this->post('getProduct', $xml, true, multi: count($skus) > 1), 'getProduct');
        $this->throwIfResponseHasError($response, 'getProduct');
        $products = [];

        $requestedSkus = array_fill_keys($skus, true);

        foreach ($this->productNodes($response) as $product) {
            $sku = trim((string) ($product->Sku ?? ''));
            $id = filter_var((string) ($product->Id ?? ''), FILTER_VALIDATE_INT);

            if ($sku === '' || ! isset($requestedSkus[$sku])) {
                continue;
            }

            if ($id === false || $id < 1) {
                throw new UnasApiException("UNAS вернул товар {$sku} без корректного ID.");
            }

            if ($id > 0) {
                $products[$sku] = $id;
            }
        }

        return $products;
    }

    /**
     * Все товары магазина (артикул => ID) одним вызовом getProduct с ContentType=minimal.
     * Это один "multi"-вызов вместо отдельного getProduct на каждую пачку.
     *
     * @return array<string, int>
     */
    public function listAllProducts(): array
    {
        $xml = $this->buildDocument('Params', function (DOMDocument $document, DOMElement $root): void {
            $this->appendText($document, $root, 'State', 'live');
            $this->appendText($document, $root, 'ContentType', 'minimal');
        });

        $timeout = (int) config('services.unas.storage_timeout', 600);
        $response = $this->parseResponse($this->post('getProduct', $xml, true, $timeout, multi: true), 'getProduct');
        $this->throwIfResponseHasError($response, 'getProduct');
        $products = [];

        foreach ($this->productNodes($response) as $product) {
            $sku = trim((string) ($product->Sku ?? ''));
            $id = filter_var((string) ($product->Id ?? ''), FILTER_VALIDATE_INT);

            if ($sku !== '') {
                $products[$sku] = $id === false ? 0 : $id;
            }
        }

        return $products;
    }

    public function findCategory(string $name, ?int $parentId): ?int
    {
        $xml = $this->buildDocument('Params', function (DOMDocument $document, DOMElement $root) use ($name, $parentId): void {
            $this->appendText($document, $root, 'Name', $name);

            if ($parentId !== null) {
                $this->appendText($document, $root, 'Parent', $parentId);
            }
        });

        // Поиск по имени может вернуть несколько категорий — считаем по строгому "multi"-лимиту
        $response = $this->parseResponse($this->post('getCategory', $xml, true, multi: true), 'getCategory');
        $this->throwIfResponseHasError($response, 'getCategory');
        $matches = [];

        foreach ($this->categoryNodes($response) as $category) {
            if (trim((string) ($category->Name ?? '')) !== $name) {
                continue;
            }

            $categoryParentId = filter_var((string) ($category->Parent->Id ?? ''), FILTER_VALIDATE_INT);

            if ($parentId !== null && ($categoryParentId === false || $categoryParentId !== $parentId)) {
                continue;
            }

            $id = filter_var((string) ($category->Id ?? ''), FILTER_VALIDATE_INT);

            if ($id === false || $id < 1) {
                throw new UnasApiException("UNAS вернул категорию «{$name}» без корректного ID.");
            }

            $matches[] = [
                'id' => $id,
                'parent_id' => $categoryParentId === false ? null : $categoryParentId,
            ];
        }

        if ($parentId === 0) {
            $topLevelMatches = array_values(array_filter(
                $matches,
                fn (array $match): bool => $match['parent_id'] === 0,
            ));

            if (count($topLevelMatches) === 1) {
                return $topLevelMatches[0]['id'];
            }

            if (count($topLevelMatches) > 1) {
                throw new UnasApiException("В UNAS найдено несколько корневых категорий «{$name}».");
            }
        }

        if (count($matches) > 1) {
            throw new UnasApiException("В UNAS найдено несколько категорий «{$name}» у одного родителя.");
        }

        return $matches[0]['id'] ?? null;
    }

    public function categoryParentId(int $categoryId): ?int
    {
        $xml = $this->buildDocument('Params', function (DOMDocument $document, DOMElement $root) use ($categoryId): void {
            $this->appendText($document, $root, 'Id', $categoryId);
        });

        $response = $this->parseResponse($this->post('getCategory', $xml, true), 'getCategory');
        $this->throwIfResponseHasError($response, 'getCategory');

        foreach ($this->categoryNodes($response) as $category) {
            $id = filter_var((string) ($category->Id ?? ''), FILTER_VALIDATE_INT);

            if ($id !== $categoryId) {
                continue;
            }

            $parentId = filter_var((string) ($category->Parent->Id ?? ''), FILTER_VALIDATE_INT);

            if ($parentId === false || $parentId < 0) {
                throw new UnasApiException("UNAS не вернул корректного родителя категории {$categoryId}.");
            }

            return $parentId;
        }

        return null;
    }

    public function createCategory(string $name, int $parentId, bool $visible, ?string $imageUrl = null): int
    {
        $xml = $this->buildDocument('Categories', function (DOMDocument $document, DOMElement $root) use ($name, $parentId, $visible, $imageUrl): void {
            $category = $document->createElement('Category');
            $root->appendChild($category);
            $this->appendText($document, $category, 'Action', 'add');
            $this->appendText($document, $category, 'Name', $name);

            $parent = $document->createElement('Parent');
            $category->appendChild($parent);
            $this->appendText($document, $parent, 'Id', $parentId);

            $display = $document->createElement('Display');
            $category->appendChild($display);
            $visibility = $visible ? 'yes' : 'no';
            $this->appendText($document, $display, 'Page', $visibility);
            $this->appendText($document, $display, 'Menu', $visibility);
            $this->appendCategoryImage($document, $category, $imageUrl);
        });

        $response = $this->parseResponse($this->post('setCategory', $xml, true), 'setCategory');
        $this->throwIfResponseHasError($response, 'setCategory');
        $categories = $this->categoryNodes($response);

        foreach ($categories as $category) {
            if (strtolower(trim((string) ($category->Status ?? ''))) !== 'ok') {
                $message = $this->itemErrorMessage($category)
                    ?? "UNAS не подтвердил создание категории «{$name}».";

                throw new UnasApiException($message);
            }

            $id = filter_var((string) ($category->Id ?? ''), FILTER_VALIDATE_INT);

            if ($id !== false && $id > 0) {
                return $id;
            }
        }

        throw new UnasApiException("UNAS не вернул ID созданной категории «{$name}».");
    }

    public function updateCategory(
        int $categoryId,
        string $name,
        int $parentId,
        bool $visible,
        ?string $imageUrl = null,
    ): void {
        $xml = $this->buildDocument('Categories', function (DOMDocument $document, DOMElement $root) use ($categoryId, $name, $parentId, $visible, $imageUrl): void {
            $category = $document->createElement('Category');
            $root->appendChild($category);
            $this->appendText($document, $category, 'Action', 'modify');
            $this->appendText($document, $category, 'Id', $categoryId);
            $this->appendText($document, $category, 'Name', $name);

            $parent = $document->createElement('Parent');
            $category->appendChild($parent);
            $this->appendText($document, $parent, 'Id', $parentId);

            $display = $document->createElement('Display');
            $category->appendChild($display);
            $visibility = $visible ? 'yes' : 'no';
            $this->appendText($document, $display, 'Page', $visibility);
            $this->appendText($document, $display, 'Menu', $visibility);
            $this->appendCategoryImage($document, $category, $imageUrl);
        });

        $response = $this->parseResponse($this->post('setCategory', $xml, true), 'setCategory');
        $this->throwIfResponseHasError($response, 'setCategory');

        foreach ($this->categoryNodes($response) as $category) {
            $responseId = filter_var((string) ($category->Id ?? ''), FILTER_VALIDATE_INT);

            if ($responseId !== $categoryId) {
                continue;
            }

            if (strtolower(trim((string) ($category->Status ?? ''))) !== 'ok') {
                throw new UnasApiException(
                    $this->itemErrorMessage($category) ?? "UNAS не подтвердил обновление категории {$categoryId}."
                );
            }

            return;
        }

        throw new UnasApiException("UNAS не подтвердил обновление категории {$categoryId}.");
    }

    public function moveCategory(int $categoryId, int $parentId): void
    {
        $xml = $this->buildDocument('Categories', function (DOMDocument $document, DOMElement $root) use ($categoryId, $parentId): void {
            $category = $document->createElement('Category');
            $root->appendChild($category);
            $this->appendText($document, $category, 'Action', 'modify');
            $this->appendText($document, $category, 'Id', $categoryId);

            $parent = $document->createElement('Parent');
            $category->appendChild($parent);
            $this->appendText($document, $parent, 'Id', $parentId);
        });

        $response = $this->parseResponse($this->post('setCategory', $xml, true), 'setCategory');
        $this->throwIfResponseHasError($response, 'setCategory');
        $categories = $this->categoryNodes($response);

        foreach ($categories as $category) {
            if (strtolower(trim((string) ($category->Status ?? ''))) !== 'ok') {
                throw new UnasApiException(
                    $this->itemErrorMessage($category) ?? "UNAS не подтвердил перенос категории {$categoryId}."
                );
            }

            $responseId = filter_var((string) ($category->Id ?? ''), FILTER_VALIDATE_INT);

            if ($responseId === $categoryId) {
                return;
            }
        }

        throw new UnasApiException("UNAS не подтвердил перенос категории {$categoryId}.");
    }

    /**
     * @param  array<int, array<string, mixed>>  $products
     * @return array<string, array{status: string, error: ?string}>
     */
    public function setProducts(array $products): array
    {
        $xml = $this->buildDocument('Products', function (DOMDocument $document, DOMElement $root) use ($products): void {
            foreach ($products as $product) {
                $this->appendProduct($document, $root, $product);
            }
        });

        $response = $this->parseResponse($this->post('setProduct', $xml, true), 'setProduct');
        $this->throwIfResponseHasError($response, 'setProduct');
        $results = [];

        foreach ($this->productNodes($response) as $product) {
            $sku = trim((string) ($product->Sku ?? ''));

            if ($sku === '') {
                continue;
            }

            $status = strtolower(trim((string) ($product->Status ?? '')));

            $results[$sku] = [
                'status' => $status === 'ok' ? 'ok' : 'error',
                'error' => $this->itemErrorMessage($product),
            ];
        }

        return $results;
    }

    /**
     * Устанавливает общий остаток товара (основной склад) через setStock.
     *
     * @param  array<string, string>  $quantities  sku => количество
     * @return array<string, array{status: string, error: ?string}>
     */
    public function setStocks(array $quantities): array
    {
        if ($quantities === []) {
            return [];
        }

        $xml = $this->buildDocument('Products', function (DOMDocument $document, DOMElement $root) use ($quantities): void {
            foreach ($quantities as $sku => $qty) {
                $node = $document->createElement('Product');
                $root->appendChild($node);
                $this->appendText($document, $node, 'Action', 'modify');
                $this->appendText($document, $node, 'Sku', (string) $sku);
                $stocks = $document->createElement('Stocks');
                $node->appendChild($stocks);
                $stock = $document->createElement('Stock');
                $stocks->appendChild($stock);
                $this->appendText($document, $stock, 'Qty', $qty);
            }
        });

        $response = $this->parseResponse($this->post('setStock', $xml, true), 'setStock');
        $this->throwIfResponseHasError($response, 'setStock');
        $results = [];

        foreach ($this->productNodes($response) as $product) {
            $sku = trim((string) ($product->Sku ?? ''));

            if ($sku === '') {
                continue;
            }

            $status = strtolower(trim((string) ($product->Status ?? '')));

            $results[$sku] = [
                'status' => $status === 'ok' ? 'ok' : 'error',
                'error' => $this->itemErrorMessage($product),
            ];
        }

        return $results;
    }

    /**
     * Создаёт/обновляет покупателей одним setCustomer.
     * Каждый покупатель — дерево [ИмяТега => значение|массив], например ['Action' => 'add', 'Email' => ..., 'Contact' => [...]].
     *
     * @param  array<int, array<string, mixed>>  $customers
     * @return array<int, array{email: string, id: ?int, status: string, error: ?string}> в порядке $customers
     */
    public function setCustomers(array $customers): array
    {
        if ($customers === []) {
            return [];
        }

        $xml = $this->buildDocument('Customers', function (DOMDocument $document, DOMElement $root) use ($customers): void {
            foreach ($customers as $customer) {
                $node = $document->createElement('Customer');
                $root->appendChild($node);
                $this->appendTree($document, $node, $customer);
            }
        });

        // Проверено 2026-12-11: пачки по 100 UNAS считает по жёсткому лимиту «>100 покупателей» (30 вызовов/час → бан)
        $multi = count($customers) >= self::SET_CUSTOMER_MULTI_FROM;
        $response = $this->parseResponse($this->post('setCustomer', $xml, true, multi: $multi), 'setCustomer');
        $this->throwIfResponseHasError($response, 'setCustomer');

        $nodes = [];
        $byEmail = [];
        $container = $response->getName() === 'Customers' ? $response : ($response->Customers ?? null);

        foreach ($container instanceof SimpleXMLElement ? ($container->Customer ?? []) : [] as $node) {
            $nodes[] = $node;
            $email = mb_strtolower(trim((string) ($node->Email ?? '')));

            if ($email !== '') {
                $byEmail[$email] = $node;
            }
        }

        $results = [];

        foreach (array_values($customers) as $index => $customer) {
            $email = mb_strtolower(trim((string) ($customer['Email'] ?? '')));
            // Сопоставляем по email, если UNAS его вернул, иначе по порядку
            $node = $byEmail[$email] ?? ($byEmail === [] ? ($nodes[$index] ?? null) : null);

            if ($node === null) {
                $results[$index] = ['email' => $email, 'id' => null, 'status' => 'error', 'error' => 'UNAS не вернул результат для покупателя.'];

                continue;
            }

            $status = strtolower(trim((string) ($node->Status ?? '')));
            $id = filter_var((string) ($node->Id ?? ''), FILTER_VALIDATE_INT);

            $results[$index] = [
                'email' => $email,
                'id' => $id === false || $id < 1 ? null : $id,
                'status' => $status === 'ok' ? 'ok' : 'error',
                'error' => $status === 'ok' ? null : ($this->itemErrorMessage($node) ?? 'Неизвестная ошибка UNAS.'),
            ];
        }

        return $results;
    }

    /**
     * Создаёт заказы одним setOrder. Результаты сопоставляются по порядку (у нового заказа ещё нет Key).
     *
     * @param  array<int, array<string, mixed>>  $orders  деревья XML-тегов, см. appendTree()
     * @return array<int, array{key: ?string, status: string, error: ?string}> в порядке $orders
     */
    public function setOrders(array $orders): array
    {
        if ($orders === []) {
            return [];
        }

        $xml = $this->buildDocument('Orders', function (DOMDocument $document, DOMElement $root) use ($orders): void {
            foreach ($orders as $order) {
                $node = $document->createElement('Order');
                $root->appendChild($node);
                $this->appendTree($document, $node, $order);
            }
        });

        $timeout = (int) config('services.unas.storage_timeout', 600);
        $response = $this->parseResponse($this->post('setOrder', $xml, true, $timeout), 'setOrder');
        $this->throwIfResponseHasError($response, 'setOrder');

        $container = $response->getName() === 'Orders' ? $response : ($response->Orders ?? null);
        $nodes = [];

        foreach ($container instanceof SimpleXMLElement ? ($container->Order ?? []) : [] as $node) {
            $nodes[] = $node;
        }

        $results = [];

        foreach (array_keys(array_values($orders)) as $index) {
            $node = $nodes[$index] ?? null;

            if ($node === null) {
                $results[$index] = ['key' => null, 'status' => 'error', 'error' => 'UNAS не вернул результат для заказа.'];

                continue;
            }

            $status = strtolower(trim((string) ($node->Status ?? '')));
            $key = trim((string) ($node->Key ?? ''));

            $results[$index] = [
                'key' => $key === '' ? null : $key,
                'status' => $status === 'ok' ? 'ok' : 'error',
                'error' => $status === 'ok' ? null : ($this->itemErrorMessage($node) ?? 'Неизвестная ошибка UNAS.'),
            ];
        }

        return $results;
    }

    /**
     * setCategory для нескольких категорий (деревья XML-тегов). Результаты — в порядке $categories.
     *
     * @param  array<int, array<string, mixed>>  $categories
     * @return array<int, array{id: ?int, status: string, error: ?string}>
     */
    public function setCategoriesTree(array $categories): array
    {
        return $this->setTree('setCategory', 'Categories', 'Category', $categories);
    }

    /**
     * setPageContent (тартальми блоки). Результаты — в порядке $contents.
     *
     * @param  array<int, array<string, mixed>>  $contents
     * @return array<int, array{id: ?int, status: string, error: ?string}>
     */
    public function setPageContentsTree(array $contents): array
    {
        return $this->setTree('setPageContent', 'PageContents', 'PageContent', $contents);
    }

    /**
     * setPage (пункты меню / страницы). Результаты — в порядке $pages.
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @return array<int, array{id: ?int, status: string, error: ?string}>
     */
    public function setPagesTree(array $pages): array
    {
        return $this->setTree('setPage', 'Pages', 'Page', $pages);
    }

    /**
     * Все страницы (пункты меню) магазина с ID привязанных тартальми блоков.
     *
     * @return array<int, array{id: int, name: string, type: string, sef_url: ?string, content_ids: array<int, int>}>
     */
    public function listPages(): array
    {
        $xml = $this->buildDocument('Params', fn () => null);
        $response = $this->parseResponse($this->post('getPage', $xml, true), 'getPage');
        $this->throwIfResponseHasError($response, 'getPage');
        $pages = [];

        foreach ($response->Page ?? [] as $page) {
            $id = filter_var((string) ($page->Id ?? ''), FILTER_VALIDATE_INT);

            if ($id === false || $id < 1) {
                continue;
            }

            $contentIds = [];

            foreach ($page->Contents->Content ?? [] as $content) {
                if (($contentId = filter_var((string) ($content->Id ?? ''), FILTER_VALIDATE_INT)) !== false && $contentId > 0) {
                    $contentIds[] = $contentId;
                }
            }

            $sef = trim((string) ($page->SefUrl ?? ''));
            $pages[] = [
                'id' => $id,
                'name' => trim((string) ($page->Name ?? '')),
                'type' => trim((string) ($page->Type ?? '')) ?: 'normal',
                'sef_url' => $sef === '' ? null : $sef,
                'content_ids' => $contentIds,
            ];
        }

        return $pages;
    }

    /**
     * Все параметры товаров магазина: имя => ID.
     *
     * @return array<string, int>
     */
    public function listProductParameters(): array
    {
        $xml = $this->buildDocument('Params', fn () => null);
        $response = $this->parseResponse($this->post('getProductParameter', $xml, true), 'getProductParameter');
        $this->throwIfResponseHasError($response, 'getProductParameter');
        $parameters = [];

        foreach ($response->ProductParameter ?? [] as $parameter) {
            $name = trim((string) ($parameter->Name ?? ''));
            $id = filter_var((string) ($parameter->Id ?? ''), FILTER_VALIDATE_INT);

            if ($name !== '' && $id !== false && $id > 0) {
                $parameters[$name] ??= $id;
            }
        }

        return $parameters;
    }

    /**
     * setProductParameter (определения параметров). Результаты — в порядке $parameters.
     *
     * @param  array<int, array<string, mixed>>  $parameters
     * @return array<int, array{id: ?int, status: string, error: ?string}>
     */
    public function setProductParametersTree(array $parameters): array
    {
        return $this->setTree('setProductParameter', 'ProductParameters', 'ProductParameter', $parameters);
    }

    /**
     * Все стикеры магазина: имя => ID (имя стикера в UNAS уникально).
     *
     * @return array<string, int>
     */
    public function listStickers(): array
    {
        $xml = $this->buildDocument('Params', fn () => null);
        $response = $this->parseResponse($this->post('getSticker', $xml, true), 'getSticker');
        $this->throwIfResponseHasError($response, 'getSticker');
        $stickers = [];

        foreach ($response->Sticker ?? [] as $sticker) {
            $name = trim((string) ($sticker->Name ?? ''));
            $id = filter_var((string) ($sticker->Id ?? ''), FILTER_VALIDATE_INT);

            if ($name !== '' && $id !== false && $id > 0) {
                $stickers[$name] = $id;
            }
        }

        return $stickers;
    }

    /**
     * setSticker (matricák). Результаты — в порядке $stickers.
     *
     * @param  array<int, array<string, mixed>>  $stickers
     * @return array<int, array{id: ?int, status: string, error: ?string}>
     */
    public function setStickersTree(array $stickers): array
    {
        return $this->setTree('setSticker', 'Stickers', 'Sticker', $stickers);
    }

    /**
     * Один покупатель по e-mail (getCustomer) — для выборочной сверки.
     *
     * @return array{id: int, points: float}|null
     */
    public function findCustomerByEmail(string $email): ?array
    {
        $xml = $this->buildDocument('Params', function (DOMDocument $document, DOMElement $root) use ($email): void {
            $this->appendText($document, $root, 'Email', $email);
        });

        $response = $this->parseResponse($this->post('getCustomer', $xml, true), 'getCustomer');
        $this->throwIfResponseHasError($response, 'getCustomer');
        $customer = $response->Customer ?? null;

        if ($customer === null || trim((string) ($customer->Id ?? '')) === '') {
            return null;
        }

        return [
            'id' => (int) $customer->Id,
            'points' => (float) ($customer->PointsAccount->Balance ?? 0),
        ];
    }

    /**
     * Один заказ по ключу (getOrder; ключ можно без префикса магазина) — для выборочной сверки.
     *
     * @return array{key: string, sum: float, items: int, email: string}|null
     */
    public function findOrderByKey(string $key): ?array
    {
        $xml = $this->buildDocument('Params', function (DOMDocument $document, DOMElement $root) use ($key): void {
            $this->appendText($document, $root, 'Key', $key);
        });

        $response = $this->parseResponse($this->post('getOrder', $xml, true), 'getOrder');
        $this->throwIfResponseHasError($response, 'getOrder');
        $order = $response->Order ?? null;

        if ($order === null || trim((string) ($order->Key ?? '')) === '') {
            return null;
        }

        return [
            'key' => trim((string) $order->Key),
            'sum' => (float) ($order->SumPriceGross ?? 0),
            'items' => count($order->Items->Item ?? []),
            'email' => mb_strtolower(trim((string) ($order->Customer->Email ?? ''))),
        ];
    }

    /**
     * Страница заказов, изменённых после $modifiedSince (getOrder TimeModStart, до 500 за вызов).
     * «Массовый» getOrder: у UNAS лимит 30 вызовов/час.
     *
     * @return list<array{key: string, email: string, sum: float, date: string, modified: string, legacy_id: ?int}>
     */
    public function listOrdersModifiedSince(int $modifiedSince, int $start, int $limit = 500): array
    {
        $xml = $this->buildDocument('Params', function (DOMDocument $document, DOMElement $root) use ($modifiedSince, $start, $limit): void {
            $this->appendText($document, $root, 'TimeModStart', (string) $modifiedSince);
            $this->appendText($document, $root, 'LimitNum', (string) $limit);
            $this->appendText($document, $root, 'LimitStart', (string) $start);
        });

        $response = $this->parseResponse($this->post('getOrder', $xml, true, (int) config('services.unas.storage_timeout', 600), multi: true), 'getOrder');
        $this->throwIfResponseHasError($response, 'getOrder');
        $orders = [];

        foreach ($response->Order ?? [] as $order) {
            $legacyId = null;

            foreach ($order->Comments->Comment ?? [] as $comment) {
                if (preg_match('~Régi webshop rendelés #(\d+)~u', (string) $comment->Text, $match)) {
                    $legacyId = (int) $match[1];
                }
            }

            $orders[] = [
                'key' => trim((string) $order->Key),
                'email' => mb_strtolower(trim((string) ($order->Customer->Email ?? ''))),
                'sum' => (float) ($order->SumPriceGross ?? 0),
                'date' => trim((string) $order->Date),
                'modified' => trim((string) $order->DateMod),
                'legacy_id' => $legacyId,
            ];
        }

        return $orders;
    }

    /**
     * setCoupon (деревья XML-тегов, Id = код купона). Результаты в порядке $coupons; у купона Id строковый,
     * поэтому 'id' в результате всегда null — смотрим только status/error.
     *
     * @param  array<int, array<string, mixed>>  $coupons
     * @return array<int, array{id: ?int, status: string, error: ?string}>
     */
    public function setCouponsTree(array $coupons): array
    {
        return $this->setTree('setCoupon', 'Coupons', 'Coupon', $coupons, matchBy: 'Id');
    }

    /**
     * Купон по коду (getCoupon) как SimpleXML или null.
     */
    public function findCoupon(string $code): ?SimpleXMLElement
    {
        $xml = $this->buildDocument('Params', function (DOMDocument $document, DOMElement $root) use ($code): void {
            $this->appendText($document, $root, 'Id', $code);
        });

        $response = $this->parseResponse($this->post('getCoupon', $xml, true), 'getCoupon');
        $this->throwIfResponseHasError($response, 'getCoupon');

        foreach ($response->Coupon ?? [] as $coupon) {
            if (trim((string) $coupon->Id) === $code) {
                return $coupon;
            }
        }

        return null;
    }

    /**
     * Удаляет заказы (setOrder Action=delete). Результаты — key => null|текст ошибки.
     *
     * @param  list<string>  $keys
     * @return array<string, ?string>
     */
    public function deleteOrders(array $keys): array
    {
        $results = [];

        foreach ($this->setOrders(array_map(fn (string $key): array => ['Action' => 'delete', 'Key' => $key], $keys)) as $index => $result) {
            $results[$keys[$index]] = $result['status'] === 'ok' ? null : (string) $result['error'];
        }

        return $results;
    }

    /**
     * Скрипты магазина (getScriptTag): Title => Id.
     *
     * @return array<string, int>
     */
    public function listScriptTags(): array
    {
        $xml = $this->buildDocument('Params', fn () => null);
        $response = $this->parseResponse($this->post('getScriptTag', $xml, true), 'getScriptTag');
        $this->throwIfResponseHasError($response, 'getScriptTag');
        $scripts = [];

        foreach ($response->ScriptTag ?? [] as $script) {
            $title = trim((string) ($script->Title ?? ''));
            $id = filter_var((string) ($script->Id ?? ''), FILTER_VALIDATE_INT);

            if ($title !== '' && $id !== false && $id > 0) {
                $scripts[$title] = $id;
            }
        }

        return $scripts;
    }

    /**
     * @param  array<int, array<string, mixed>>  $scripts
     * @return array<int, array{id: ?int, status: string, error: ?string}>
     */
    public function setScriptTagsTree(array $scripts): array
    {
        return $this->setTree('setScriptTag', 'ScriptTags', 'ScriptTag', $scripts);
    }

    /**
     * setProduct для нескольких товаров (деревья XML-тегов). Результаты — в порядке $products
     * (сопоставление по Sku, если UNAS его вернул).
     *
     * @param  array<int, array<string, mixed>>  $products
     * @return array<int, array{id: ?int, status: string, error: ?string}>
     */
    public function setProductsTree(array $products): array
    {
        $timeout = (int) config('services.unas.storage_timeout', 600);

        return $this->setTree('setProduct', 'Products', 'Product', $products, $timeout, 'Sku');
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{id: ?int, status: string, error: ?string}>
     */
    private function setTree(string $endpoint, string $rootName, string $itemName, array $items, ?int $timeout = null, ?string $matchBy = null): array
    {
        if ($items === []) {
            return [];
        }

        $items = array_values($items);
        $xml = $this->buildDocument($rootName, function (DOMDocument $document, DOMElement $root) use ($items, $itemName): void {
            foreach ($items as $item) {
                $node = $document->createElement($itemName);
                $root->appendChild($node);
                $this->appendTree($document, $node, $item);
            }
        });

        $response = $this->parseResponse($this->post($endpoint, $xml, true, $timeout), $endpoint);
        $this->throwIfResponseHasError($response, $endpoint);

        $container = $response->getName() === $rootName ? $response : ($response->{$rootName} ?? null);
        $found = $container instanceof SimpleXMLElement && isset($container->{$itemName}) ? $container->{$itemName} : null;
        // Корень ответа не всегда совпадает с запросом (в документации setSticker отвечает <ProductParameters>) —
        // тогда берём дочерние элементы корня по порядку
        $found ??= $response->children();
        $nodes = [];
        $byKey = [];

        foreach ($found as $node) {
            $nodes[] = $node;

            if ($matchBy !== null && ($key = trim((string) ($node->{$matchBy} ?? ''))) !== '') {
                $byKey[$key] = $node;
            }
        }

        $results = [];

        foreach ($items as $index => $item) {
            $key = $matchBy !== null ? trim((string) ($item[$matchBy] ?? '')) : '';
            $node = $byKey[$key] ?? ($byKey === [] ? ($nodes[$index] ?? null) : null);

            if ($node === null) {
                $results[$index] = ['id' => null, 'status' => 'error', 'error' => 'UNAS не вернул результат.'];

                continue;
            }

            $status = strtolower(trim((string) ($node->Status ?? '')));
            $id = filter_var((string) ($node->Id ?? ''), FILTER_VALIDATE_INT);

            $results[$index] = [
                'id' => $id === false || $id < 1 ? null : $id,
                'status' => $status === 'ok' ? 'ok' : 'error',
                'error' => $status === 'ok' ? null : ($this->itemErrorMessage($node) ?? 'Неизвестная ошибка UNAS.'),
            ];
        }

        return $results;
    }

    /**
     * Рекурсивно добавляет [Тег => значение]; список (array_is_list) повторяет тег для каждого элемента.
     *
     * @param  array<string, mixed>  $tree
     */
    private function appendTree(DOMDocument $document, DOMElement $parent, array $tree): void
    {
        foreach ($tree as $name => $value) {
            if ($this->isEmptyTree($value)) {
                continue;
            }

            if (! is_array($value)) {
                $this->appendText($document, $parent, $name, is_bool($value) ? ($value ? 'yes' : 'no') : $value);

                continue;
            }

            foreach (array_is_list($value) ? $value : [$value] as $item) {
                if ($this->isEmptyTree($item)) {
                    continue;
                }

                // Список скаляров: <Tag>a</Tag><Tag>b</Tag>
                if (! is_array($item)) {
                    $this->appendText($document, $parent, $name, $item);

                    continue;
                }

                $element = $document->createElement($name);
                $parent->appendChild($element);
                $this->appendTree($document, $element, $item);
            }
        }
    }

    /** null, [] или массив, в котором все значения пустые (например, Addresses без адресов). */
    private function isEmptyTree(mixed $value): bool
    {
        if ($value === null || $value === []) {
            return true;
        }

        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (! $this->isEmptyTree($item)) {
                return false;
            }
        }

        return true;
    }

    private function appendProduct(DOMDocument $document, DOMElement $root, array $product): void
    {
        $node = $document->createElement('Product');
        $root->appendChild($node);

        $this->appendText($document, $node, 'Action', $product['action']);
        $this->appendText($document, $node, 'Id', $product['id'] ?? null);
        $this->appendText($document, $node, 'Sku', $product['sku']);
        $this->appendText($document, $node, 'Name', $product['name']);
        $this->appendText($document, $node, 'Unit', $product['unit'] ?? null);

        if (! empty($product['statuses'])) {
            $statuses = $document->createElement('Statuses');
            $node->appendChild($statuses);

            foreach ($product['statuses'] as $status) {
                $statusNode = $document->createElement('Status');
                $statuses->appendChild($statusNode);
                $this->appendText($document, $statusNode, 'Type', $status['type']);
                $this->appendText($document, $statusNode, 'Value', $status['value']);
            }
        }

        if (! empty($product['categories'])) {
            $categories = $document->createElement('Categories');
            $node->appendChild($categories);

            foreach ($product['categories'] as $category) {
                $categoryNode = $document->createElement('Category');
                $categories->appendChild($categoryNode);
                $this->appendText($document, $categoryNode, 'Type', $category['type']);
                $this->appendText($document, $categoryNode, 'Id', $category['id']);
            }
        }

        if (! empty($product['prices'])) {
            $prices = $document->createElement('Prices');
            $node->appendChild($prices);
            $this->appendText($document, $prices, 'Vat', $product['prices']['vat']);

            foreach ($product['prices']['price'] as $price) {
                $priceNode = $document->createElement('Price');
                $prices->appendChild($priceNode);
                $this->appendText($document, $priceNode, 'Type', $price['type']);
                $this->appendText($document, $priceNode, 'Net', $price['net']);
                $this->appendText($document, $priceNode, 'Gross', $price['gross']);
                $this->appendText($document, $priceNode, 'Start', $price['start'] ?? null);
                $this->appendText($document, $priceNode, 'End', $price['end'] ?? null);
            }
        }

        if (! empty($product['params'])) {
            $params = $document->createElement('Params');
            $node->appendChild($params);

            foreach ($product['params'] as $parameter) {
                $parameterNode = $document->createElement('Param');
                $params->appendChild($parameterNode);
                $this->appendText($document, $parameterNode, 'Id', $parameter['id'] ?? null);
                $this->appendText($document, $parameterNode, 'Type', $parameter['type'] ?? null);
                $this->appendText($document, $parameterNode, 'Name', $parameter['name'] ?? null);
                $this->appendText($document, $parameterNode, 'Value', $parameter['value'] ?? null);
            }
        }

        if (! empty($product['description'])) {
            $description = $document->createElement('Description');
            $node->appendChild($description);
            $this->appendText($document, $description, 'Short', $product['description']['short'] ?? null);
            $this->appendText($document, $description, 'Long', $product['description']['long'] ?? null);

            if (isset($product['description']['long_is_html'])) {
                $this->appendText($document, $description, 'LongIsHtml', $product['description']['long_is_html']);
            }
        }

        if (! empty($product['images'])) {
            $images = $document->createElement('Images');
            $node->appendChild($images);
            $this->appendText($document, $images, 'DefaultFilename', $product['images']['default_filename'] ?? null);
            $this->appendText($document, $images, 'DefaultAlt', $product['images']['default_alt'] ?? null);
            // Без Version UNAS не заменяет уже существующие картинки товара (Import срабатывает только для пустых)
            $this->appendText($document, $images, 'Version', $product['images']['version'] ?? null);

            foreach ($product['images']['images'] as $image) {
                $imageNode = $document->createElement('Image');
                $images->appendChild($imageNode);
                $this->appendText($document, $imageNode, 'Type', $image['type']);
                $this->appendText($document, $imageNode, 'Id', $image['id'] ?? null);
                $this->appendText($document, $imageNode, 'Filename', $image['filename'] ?? null);
                $this->appendText($document, $imageNode, 'Alt', $image['alt'] ?? null);

                foreach ($image['image_import'] ?? [] as $import) {
                    $importNode = $document->createElement('Import');
                    $imageNode->appendChild($importNode);
                    $this->appendText($document, $importNode, 'Url', $import['url'] ?? null);
                }
            }
        }

        if (! empty($product['additional_products'])) {
            $additionalProducts = $document->createElement('AdditionalProducts');
            $node->appendChild($additionalProducts);

            foreach ($product['additional_products'] as $relatedProduct) {
                // Именно AdditionalProduct: с <Product> UNAS отвечает ok, но связь не сохраняет
                $relatedNode = $document->createElement('AdditionalProduct');
                $additionalProducts->appendChild($relatedNode);
                $this->appendText($document, $relatedNode, 'Id', $relatedProduct['id'] ?? null);
                $this->appendText($document, $relatedNode, 'Sku', $relatedProduct['sku']);
                $this->appendText($document, $relatedNode, 'Name', $relatedProduct['name']);
            }
        }

        if (! empty($product['meta'])) {
            $meta = $document->createElement('Meta');
            $node->appendChild($meta);
            $this->appendText($document, $meta, 'Title', $product['meta']['title'] ?? null);
            $this->appendText($document, $meta, 'Description', $product['meta']['description'] ?? null);
            $this->appendText($document, $meta, 'Keywords', $product['meta']['keywords'] ?? null);
            $this->appendText($document, $meta, 'Robots', $product['meta']['robots'] ?? null);
        }

        if (! empty($product['stocks'])) {
            $stocks = $document->createElement('Stocks');
            $node->appendChild($stocks);
            $stockStatus = $document->createElement('Status');
            $stocks->appendChild($stockStatus);
            $this->appendText($document, $stockStatus, 'Active', $product['stocks']['active'] ?? null);
            $this->appendText($document, $stockStatus, 'Empty', $product['stocks']['empty'] ?? null);
        }

        $this->appendText($document, $node, 'MinimumQty', $product['minimum_qty'] ?? null);
        $this->appendText($document, $node, 'MaximumQty', $product['maximum_qty'] ?? null);
    }

    private function appendCategoryImage(DOMDocument $document, DOMElement $category, ?string $imageUrl): void
    {
        if ($imageUrl === null || $imageUrl === '') {
            return;
        }

        $image = $document->createElement('Image');
        $category->appendChild($image);
        $import = $document->createElement('Import');
        $image->appendChild($import);
        $this->appendText($document, $import, 'Url', $imageUrl);
    }

    private function appendText(
        DOMDocument $document,
        DOMElement $parent,
        string $name,
        int|float|string|null $value,
    ): void {
        if ($value === null) {
            return;
        }

        $element = $document->createElement($name);
        $element->appendChild($document->createTextNode((string) $value));
        $parent->appendChild($element);
    }

    private function buildDocument(string $rootName, callable $build): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->createElement($rootName);
        $document->appendChild($root);
        $build($document, $root);

        $xml = $document->saveXML();

        if ($xml === false) {
            throw new UnasApiException("Не удалось сформировать XML-запрос UNAS ({$rootName}).");
        }

        return $xml;
    }

    /**
     * Загружает файлы в Fájlkezelő через setStorage (UNAS сам скачивает файл по Url).
     * Если $folder не пустая, она создаётся в том же запросе (ошибка "уже существует" игнорируется).
     *
     * @param  array<int, array{name: string, url: string}>  $files
     * @return array<int, array{status: string, error: ?string}> результаты в порядке $files
     */
    public function uploadStorageFiles(string $folder, array $files): array
    {
        if ($files === []) {
            return [];
        }

        $folder = trim($folder, '/');

        // Если папка уже есть, UNAS отвечает HTTP 400 "Folder already exists!" и не обрабатывает остальные элементы
        // запроса — тогда повторяем без create_folder. Известные папки храним в кэше (по магазину), иначе каждая
        // задача тратила бы лишний setStorage из лимита 30/час.
        $folderKey = 'unas-storage-folder:'.md5((string) config('services.unas.api_key')).':'.$folder;
        $known = $folder === '' || isset($this->existingStorageFolders[$folder]) || Cache::has($folderKey);

        try {
            $results = $this->sendStorageFiles($folder, $files, ! $known);
        } catch (UnasApiException $exception) {
            if (! str_contains($exception->getMessage(), 'already exists')) {
                throw $exception;
            }

            $results = $this->sendStorageFiles($folder, $files, false);
        }

        if ($folder !== '') {
            $this->existingStorageFolders[$folder] = true;
            Cache::forever($folderKey, true);
        }

        return $results;
    }

    /**
     * @param  array<int, array{name: string, url: string}>  $files
     * @return array<int, array{status: string, error: ?string}>
     */
    private function sendStorageFiles(string $folder, array $files, bool $createFolder): array
    {
        $xml = $this->buildDocument('StorageItems', function (DOMDocument $document, DOMElement $root) use ($folder, $files, $createFolder): void {
            if ($createFolder) {
                $item = $document->createElement('StorageItem');
                $root->appendChild($item);
                $this->appendText($document, $item, 'Action', 'create_folder');
                $this->appendText($document, $item, 'Folder', $folder);
            }

            foreach ($files as $file) {
                $item = $document->createElement('StorageItem');
                $root->appendChild($item);
                $this->appendText($document, $item, 'Action', 'upload_file');

                if ($folder !== '') {
                    $this->appendText($document, $item, 'Folder', $folder);
                }

                $this->appendText($document, $item, 'Url', $file['url']);
                $this->appendText($document, $item, 'Name', $file['name']);
            }
        });

        $timeout = (int) config('services.unas.storage_timeout', 600);
        $response = $this->parseResponse($this->post('setStorage', $xml, true, $timeout), 'setStorage');
        $this->throwIfResponseHasError($response, 'setStorage');

        $items = [];
        foreach ($response->StorageItem ?? [] as $item) {
            $items[] = $item;
        }

        if ($createFolder && $items !== [] && trim((string) $items[0]->Action) === 'create_folder') {
            array_shift($items);
        }

        $results = [];
        foreach (array_values($files) as $index => $file) {
            $item = $items[$index] ?? null;

            if ($item === null) {
                $results[$index] = ['status' => 'error', 'error' => 'UNAS не вернул результат для файла.'];

                continue;
            }

            $status = strtolower(trim((string) ($item->Status ?? '')));
            $results[$index] = [
                'status' => $status === 'ok' ? 'ok' : 'error',
                'error' => $status === 'ok' ? null : ($this->itemErrorMessage($item) ?? 'Неизвестная ошибка UNAS.'),
            ];
        }

        return $results;
    }

    /**
     * Список файлов папки Fájlkezelő: имя => публичный URL.
     *
     * @return array<string, string>
     */
    public function listStorageFiles(string $folder): array
    {
        $xml = $this->buildDocument('Params', function (DOMDocument $document, DOMElement $root) use ($folder): void {
            $this->appendText($document, $root, 'Type', 'file');
            $folder = trim($folder, '/');

            if ($folder !== '') {
                $this->appendText($document, $root, 'Folder', $folder);
            }
        });

        $response = $this->parseResponse($this->post('getStorage', $xml, true), 'getStorage');
        $this->throwIfResponseHasError($response, 'getStorage');
        $files = [];

        foreach ($response->StorageItem ?? [] as $item) {
            $name = trim((string) ($item->Name ?? ''));
            $url = trim((string) ($item->Url ?? ''));

            if ($name !== '' && $url !== '') {
                $files[$name] = $url;
            }
        }

        return $files;
    }

    /**
     * @param  bool  $multi  запрос нескольких записей (у UNAS для get* с несколькими записями отдельный, жёсткий лимит)
     */
    private function post(string $endpoint, string $body, bool $authenticated, ?int $timeout = null, bool $multi = false, bool $retriedAfterLogin = false): string
    {
        // Токен получаем до резервирования лимита эндпоинта (login учитывается отдельно)
        $token = $authenticated ? $this->token() : null;

        app(UnasRateLimiter::class)->attempt($endpoint, $multi);

        $request = Http::accept('application/xml')
            ->timeout($timeout ?? (int) config('services.unas.timeout', 30))
            ->connectTimeout((int) config('services.unas.connect_timeout', 10))
            ->withBody($body, 'application/xml');

        if ($token !== null) {
            $request = $request->withToken($token);
        }

        $response = $request->post($this->endpointUrl($endpoint));

        // "Too much getProduct query, IP is banned till 12.03.2026 15:01:59!" — бан на всё API магазина.
        // Запоминаем и прекращаем любые вызовы до его окончания (повторные нарушения продлевают бан).
        $banSeconds = app(UnasRateLimiter::class)->registerBanFromResponse($response->body());

        if ($banSeconds !== null) {
            throw new UnasRateLimitException('ban', $banSeconds);
        }

        // Токен истёк (живёт 2 часа; долгие команды и ожидание лимита) — новый login и один повтор
        if ($authenticated && ! $retriedAfterLogin && ! $response->successful() && preg_match('~expired\s+token|invalid\s+token~i', $response->body())) {
            $this->forgetToken();

            return $this->post($endpoint, $body, $authenticated, $timeout, $multi, retriedAfterLogin: true);
        }

        if (! $response->successful()) {
            $message = $this->tryExtractErrorMessage($response->body())
                ?? null;
            $statusMessage = "UNAS {$endpoint} вернул HTTP {$response->status()}";

            throw new UnasApiException($statusMessage.($message === null ? '.' : ": {$message}"));
        }

        return $response->body();
    }

    private function tokenCacheKey(): string
    {
        return 'unas-token:'.sha1(trim((string) config('services.unas.api_key')).'|'.config('services.unas.base_url'));
    }

    private function forgetToken(): void
    {
        $this->token = null;
        Cache::forget($this->tokenCacheKey());
    }

    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        $apiKey = trim((string) config('services.unas.api_key'));

        if ($apiKey === '') {
            throw new UnasApiException('Не задан UNAS_API_KEY в .env.');
        }

        // Токен UNAS живёт 2 часа — делим его между задачами очереди, чтобы не тратить login-вызовы
        $cacheKey = $this->tokenCacheKey();
        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $this->token = $cached;
        }

        $loginXml = $this->buildDocument('Params', function (DOMDocument $document, DOMElement $root) use ($apiKey): void {
            $this->appendText($document, $root, 'ApiKey', $apiKey);
        });
        $response = $this->parseResponse($this->post('login', $loginXml, false), 'login');
        $this->throwIfResponseHasError($response, 'login');
        $token = trim((string) ($response->Token ?? $response->Login->Token ?? ''));

        if ($token === '') {
            throw new UnasApiException('UNAS не вернул токен авторизации.');
        }

        Cache::put($cacheKey, $token, now()->addMinutes(100));

        return $this->token = $token;
    }

    private function endpointUrl(string $endpoint): string
    {
        $baseUrl = rtrim(trim((string) config('services.unas.base_url')), '/');
        $scheme = parse_url($baseUrl, PHP_URL_SCHEME);
        $host = parse_url($baseUrl, PHP_URL_HOST);

        if ($scheme !== 'https' || ! is_string($host) || $host === '') {
            throw new UnasApiException('UNAS_BASE_URL должен быть корректным HTTPS URL.');
        }

        return "{$baseUrl}/{$endpoint}";
    }

    private function parseResponse(string $body, string $operation): SimpleXMLElement
    {
        $previousErrorMode = libxml_use_internal_errors(true);

        try {
            $response = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorMode);
        }

        if (! $response instanceof SimpleXMLElement) {
            throw new UnasApiException("UNAS вернул некорректный XML для операции {$operation}.");
        }

        return $response;
    }

    private function throwIfResponseHasError(SimpleXMLElement $response, string $operation): void
    {
        $message = $this->responseErrorMessage($response);

        if ($message !== null) {
            throw new UnasApiException("UNAS {$operation}: {$message}");
        }
    }

    private function responseErrorMessage(SimpleXMLElement $response): ?string
    {
        if (! isset($response->Error)) {
            return null;
        }

        $message = trim((string) ($response->Error->ErrorMessage ?? $response->Error));

        return $message !== '' ? $message : null;
    }

    private function itemErrorMessage(SimpleXMLElement $item): ?string
    {
        if (isset($item->Error)) {
            $message = trim((string) ($item->Error->ErrorMessage ?? $item->Error));

            return $message !== '' ? $message : null;
        }

        $message = trim((string) ($item->ErrorMessage ?? ''));

        return $message !== '' ? $message : null;
    }

    private function tryExtractErrorMessage(string $body): ?string
    {
        $previousErrorMode = libxml_use_internal_errors(true);

        try {
            $response = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorMode);
        }

        if ($response instanceof SimpleXMLElement && ($message = $this->responseErrorMessage($response)) !== null) {
            return $message;
        }

        // Ошибки по отдельным товарам/категориям: <Products><Product><Sku>..</Sku><Error><![CDATA[..]]></Error>
        if ($response instanceof SimpleXMLElement) {
            $itemMessages = [];

            $customers = $response->getName() === 'Customers' ? ($response->Customer ?? []) : [];
            // <StorageItems><StorageItem><Action>upload_file</Action><Error>You have reached your storage limit!…</Error>
            // и так же <Pages><Page>…, <PageContents><PageContent>…
            $storageItems = in_array($response->getName(), ['StorageItems', 'Pages', 'PageContents'], true) ? $response->children() : [];

            foreach ([$this->productNodes($response), $this->categoryNodes($response), $customers, $storageItems] as $items) {
                foreach ($items as $item) {
                    $itemMessage = $this->itemErrorMessage($item);

                    if ($itemMessage !== null) {
                        $key = trim((string) ($item->Sku ?? $item->Email ?? $item->Id ?? $item->Name ?? $item->Action ?? ''));
                        $itemMessages[] = $key === '' ? $itemMessage : "{$key}: {$itemMessage}";
                    }
                }
            }

            if ($itemMessages !== []) {
                return mb_substr(implode('; ', $itemMessages), 0, 500);
            }
        }

        $json = json_decode($body, true);

        if (json_last_error() === JSON_ERROR_NONE && ($message = $this->findJsonErrorMessage($json)) !== null) {
            return $message;
        }

        $message = trim(preg_replace('/\s+/u', ' ', strip_tags($body)) ?? '');

        return $message === '' ? null : mb_substr($message, 0, 500);
    }

    private function findJsonErrorMessage(mixed $value): ?string
    {
        if (! is_array($value)) {
            return is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        foreach (['errormessage', 'error_message', 'message', 'error', 'detail', 'title'] as $key) {
            foreach ($value as $itemKey => $item) {
                if (strtolower((string) $itemKey) !== $key) {
                    continue;
                }

                if (($message = $this->findJsonErrorMessage($item)) !== null) {
                    return $message;
                }
            }
        }

        foreach ($value as $item) {
            if (is_array($item) && ($message = $this->findJsonErrorMessage($item)) !== null) {
                return $message;
            }
        }

        return null;
    }

    /**
     * @return iterable<SimpleXMLElement>
     */
    private function productNodes(SimpleXMLElement $response): iterable
    {
        $products = $response->getName() === 'Products'
            ? $response
            : ($response->Products ?? null);

        return $products instanceof SimpleXMLElement
            ? ($products->Product ?? [])
            : [];
    }

    /**
     * @return iterable<SimpleXMLElement>
     */
    private function categoryNodes(SimpleXMLElement $response): iterable
    {
        $categories = $response->getName() === 'Categories'
            ? $response
            : ($response->Categories ?? null);

        return $categories instanceof SimpleXMLElement
            ? ($categories->Category ?? [])
            : [];
    }
}
