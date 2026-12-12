<?php

namespace App\Services;

use App\Models\LegacyCategory;
use App\Models\LegacyGallery;
use App\Models\LegacyLabel;
use App\Models\LegacyManufacturer;
use App\Models\LegacyNews;
use App\Models\LegacyPage;
use App\Models\LegacyProduct;
use App\Support\LegacyWebshop;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Импорт каталога старого вебшопа (MySQL florapack_webshop) в таблицы legacy_*:
 * производители → категории (дерево) → товары (+ связи с категориями и сопутствующими товарами).
 *
 * Повторный импорт обновляет данные. Если у уже загруженной в UNAS записи изменились данные,
 * её UNAS-статус сбрасывается, чтобы её отправили заново.
 */
class LegacyCatalogImportService
{
    public const SITE_URL = 'https://www.florapack.hu';

    private const LANG = 1;

    /** Поля, изменение которых не требует повторной полной отправки в UNAS (служебные и остаток). */
    private const UNAS_FIELDS = [
        'unas_id', 'unas_status', 'unas_error', 'unas_uploaded_at', 'unas_images_hash', 'unas_relations_at',
        'unas_page_id', 'unas_content_id', 'unas_gallery_content_id', 'unas_description_hash', 'unas_order_unlocked_at',
        // Остаток отправляется отдельно — «Készlet szinkron» (LegacyStockSyncService), без полной отправки товара
        'stock',
    ];

    private Connection $db;

    /**
     * @return array{manufacturers: array<string, int>, categories: array<string, int>, products: array<string, int>}
     */
    public function import(): array
    {
        $this->db = DB::connection('florapack');

        return [
            'manufacturers' => $this->importManufacturers(),
            'categories' => $this->importCategories(),
            'labels' => $this->importLabels(),
            'products' => $this->importProducts(),
            'attachments' => $this->importProductAttachments(),
            'pages' => $this->importPages(),
            'news' => $this->importNews(),
            'galleries' => $this->importGalleries(),
        ];
    }

    /**
     * Прикреплённые документы товаров (ci_product_files → /files/products/files/{product_id}/{name}).
     * Статус выгрузки не сбрасываем: блок «Csatolmányok» попадает в описание, а изменившиеся
     * описания отправляет «Leírások frissítése a UNAS-ban».
     *
     * @return array{products: int, files: int, updated: int}
     */
    public function importProductAttachments(): array
    {
        $this->db ??= DB::connection('florapack');
        $files = $this->db->table('ci_product_files')->orderBy('id')->get(['product_id', 'name', 'title'])->groupBy('product_id');
        $stats = ['products' => 0, 'files' => 0, 'updated' => 0];

        LegacyProduct::query()->select(['id', 'legacy_id', 'attachments'])->chunkById(500, function (Collection $products) use ($files, &$stats): void {
            foreach ($products as $product) {
                $attachments = ($files[$product->legacy_id] ?? collect())
                    ->map(fn (object $file): array => ['name' => trim((string) $file->name), 'title' => LegacyWebshop::clean($file->title)])
                    ->filter(fn (array $file): bool => $file['name'] !== '')
                    ->unique('name')
                    ->values()
                    ->all();

                if ($attachments !== []) {
                    $stats['products']++;
                    $stats['files'] += count($attachments);
                }

                if (($product->attachments ?? []) !== $attachments) {
                    $product->forceFill(['attachments' => $attachments === [] ? null : $attachments])->saveQuietly();
                    $stats['updated']++;
                }
            }
        });

        return $stats;
    }

    /**
     * Галереи (ci_galleries) с картинками (ci_gallery_images → ci_files, подписи из ci_files_data).
     *
     * @return array<string, int>
     */
    private function importGalleries(): array
    {
        $stats = $this->emptyStats();
        $seo = $this->seo('gallery');
        $images = $this->db->table('ci_gallery_images as gi')
            ->join('ci_files as f', 'f.id', '=', 'gi.file_id')
            ->leftJoin('ci_files_data as d', fn ($join) => $join->on('d.file_id', '=', 'f.id')->where('d.language_id', self::LANG))
            ->orderBy('gi.gallery_id')
            ->orderBy('f.id')
            ->get(['gi.gallery_id', 'f.file_path', 'f.file_name', 'd.alt', 'd.title'])
            ->groupBy('gallery_id');

        foreach ($this->db->table('ci_galleries')->where('language', self::LANG)->orderBy('id')->get() as $row) {
            $gallerySeo = $seo[$row->id] ?? [];

            $this->upsert(LegacyGallery::class, ['legacy_id' => (int) $row->id], [
                'title' => trim((string) $row->title),
                'sef_url' => $this->sefUrl($gallerySeo['url'] ?? null) ?? $this->sefUrl($row->title),
                // Описание из одной точки и т.п. не переносим
                'description' => mb_strlen(trim(html_entity_decode(strip_tags((string) $row->description)))) > 3 ? $this->html($row->description) : null,
                'active' => (bool) $row->active,
                'images' => collect($images[$row->id] ?? [])
                    ->map(fn (object $image): array => [
                        'path' => '/'.trim((string) $image->file_path, '/').'/'.$image->file_name,
                        'alt' => LegacyWebshop::clean($image->alt),
                        'title' => LegacyWebshop::clean($image->title),
                    ])
                    ->unique('path')
                    ->values()
                    ->all(),
                'meta_title' => $gallerySeo['title'] ?? null,
                'meta_description' => $gallerySeo['description'] ?? null,
                'meta_keywords' => $gallerySeo['keywords'] ?? null,
            ], $stats);
        }

        return $stats;
    }

    /**
     * Новости (ci_news) с SEO-URL (ci_routes) и мета-данными.
     *
     * @return array<string, int>
     */
    private function importNews(): array
    {
        $stats = $this->emptyStats();
        $seo = $this->seo('news');
        $timestamp = fn (mixed $value): ?string => match (true) {
            ! $value => null,
            is_numeric($value) => date('Y-m-d H:i:s', (int) $value),
            default => date('Y-m-d H:i:s', strtotime((string) $value) ?: time()),
        };

        foreach ($this->db->table('ci_news')->where('language', self::LANG)->orderBy('id')->get() as $row) {
            $newsSeo = $seo[$row->id] ?? [];

            $this->upsert(LegacyNews::class, ['legacy_id' => (int) $row->id], [
                'title' => trim((string) $row->title),
                'sef_url' => $this->sefUrl($newsSeo['url'] ?? null) ?? $this->sefUrl($row->title),
                'teaser' => $this->html($row->teaser),
                'body' => $this->html($row->body),
                'published' => (bool) $row->published,
                'published_at' => $timestamp($row->created),
                'meta_title' => $newsSeo['title'] ?? null,
                'meta_description' => $newsSeo['description'] ?? null,
                'meta_keywords' => $newsSeo['keywords'] ?? null,
                'legacy_updated_at' => $timestamp($row->updated ?: $row->created),
            ], $stats);
        }

        return $stats;
    }

    /**
     * Тартальми страницы (ci_pages) с SEO-URL (ci_routes) и мета-данными.
     *
     * @return array<string, int>
     */
    private function importPages(): array
    {
        $stats = $this->emptyStats();
        $seo = $this->seo('page');

        foreach ($this->db->table('ci_pages')->where('language', self::LANG)->orderBy('id')->get() as $row) {
            $pageSeo = $seo[$row->id] ?? [];
            $updated = $row->updated ?: $row->created;

            $this->upsert(LegacyPage::class, ['legacy_id' => (int) $row->id], [
                'title' => trim((string) $row->page_title),
                'menu_title' => LegacyWebshop::clean($row->menu_title),
                'sef_url' => $this->sefUrl($pageSeo['url'] ?? null),
                'content' => $this->html($row->content),
                'active' => (bool) $row->active,
                'menu' => (bool) $row->menu,
                'footer_menu' => (bool) $row->footmenu,
                'contact_form' => (bool) $row->contact_form,
                'front_page' => (bool) $row->front_page,
                'meta_title' => $pageSeo['title'] ?? null,
                'meta_description' => $pageSeo['description'] ?? null,
                'meta_keywords' => $pageSeo['keywords'] ?? null,
                'legacy_updated_at' => match (true) {
                    ! $updated => null,
                    is_numeric($updated) => date('Y-m-d H:i:s', (int) $updated),
                    default => date('Y-m-d H:i:s', strtotime((string) $updated) ?: time()),
                },
            ], $stats);
        }

        return $stats;
    }

    /**
     * Метки → стикеры. Настройки отображения (позиция, размер, вкл/выкл) задаются при создании
     * и дальше не перезаписываются — их можно менять во вкладке «Matricák».
     *
     * @return array<string, int>
     */
    private function importLabels(): array
    {
        $stats = $this->emptyStats();
        $usage = $this->db->table('ci_product_labels')->selectRaw('label_id, COUNT(*) c')->groupBy('label_id')->pluck('c', 'label_id');

        foreach ($this->db->table('ci_labels')->orderBy('position')->orderBy('id')->get() as $row) {
            $data = [
                'name' => trim((string) $row->name),
                'image' => LegacyWebshop::clean($row->image),
                'image_url' => ($image = LegacyWebshop::clean($row->image)) ? self::SITE_URL.'/files/images/product_labels/'.rawurlencode($image) : null,
                'legacy_position' => (int) $row->position,
            ];

            if (! LegacyLabel::query()->where('legacy_id', $row->id)->exists()) {
                $auto = LegacyLabel::DEFAULT_AUTO[$data['name']] ?? null;
                $data += [
                    'position' => LegacyLabel::LEGACY_POSITION_MAP[(int) $row->position] ?? 'on_top_left',
                    // Метки без товаров не создаём в UNAS, пока их не включат вручную (кроме автоматических)
                    'enabled' => $auto !== null || (int) ($usage[$row->id] ?? 0) > 0,
                    'auto_condition' => $auto ?? 'manual',
                    'sticker_size' => 'medium',
                    'background_color' => LegacyLabel::defaultBackground($data['name']),
                ];
            }

            $this->upsert(LegacyLabel::class, ['legacy_id' => (int) $row->id], $data, $stats);
        }

        return $stats;
    }

    /**
     * @return array<string, int>
     */
    private function importManufacturers(): array
    {
        $stats = $this->emptyStats();

        foreach ($this->db->table('ci_manufacturers')->orderBy('id')->get() as $row) {
            $this->upsert(LegacyManufacturer::class, ['legacy_id' => (int) $row->id], [
                'name' => trim((string) $row->name),
                'discount' => (float) $row->discount,
                'active' => (bool) $row->active,
                'short_description' => LegacyWebshop::clean($row->short_description),
                'description' => LegacyWebshop::clean($row->description),
            ], $stats);
        }

        return $stats;
    }

    /**
     * Nested set (lft/rgt) → parent_id. Корень «Categories» (depth 0) остаётся в таблице, но в UNAS не отправляется.
     *
     * @return array<string, int>
     */
    private function importCategories(): array
    {
        $stats = $this->emptyStats();
        $details = $this->db->table('ci_categories_details')->where('language_id', self::LANG)->get()->keyBy('category_id');
        $images = $this->db->table('ci_category_images')
            ->where('type', 'category')
            ->orderByDesc('subcat_img')
            ->orderByDesc('title_img')
            ->orderBy('id')
            ->get()
            ->unique('cid')
            ->keyBy('cid');
        $seo = $this->seo('category');

        $stack = []; // [[rgt, local id], ...]

        DB::transaction(function () use ($details, $images, $seo, &$stack, &$stats): void {
            foreach ($this->db->table('ci_categories')->orderBy('lft')->get() as $row) {
                while ($stack !== [] && end($stack)[0] < $row->lft) {
                    array_pop($stack);
                }

                $detail = $details[$row->id] ?? null;
                $image = $images[$row->id] ?? null;
                $discount = (float) $row->discount > 0 ? (float) $row->discount : (float) ($detail->discount ?? 0);

                $category = $this->upsert(LegacyCategory::class, ['legacy_id' => (int) $row->id], [
                    'parent_id' => $stack === [] ? null : end($stack)[1],
                    'name' => trim((string) (LegacyWebshop::clean($detail->translated_name ?? null) ?? $row->name)),
                    'active' => (bool) $row->active,
                    'discount' => $discount,
                    'lft' => (int) $row->lft,
                    'rgt' => (int) $row->rgt,
                    'depth' => count($stack),
                    'short_description' => $this->html($detail->short_description ?? null),
                    'description' => $this->html($detail->description ?? null),
                    'image_url' => $image ? self::SITE_URL.'/files/categories/images/original/'.$row->id.'/'.rawurlencode($image->filename) : null,
                    'sef_url' => $this->sefUrl($seo[$row->id]['url'] ?? null),
                    'meta_title' => $seo[$row->id]['title'] ?? null,
                    'meta_description' => $seo[$row->id]['description'] ?? null,
                    'meta_keywords' => $seo[$row->id]['keywords'] ?? null,
                ], $stats);

                $stack[] = [(int) $row->rgt, $category->id];
            }
        });

        return $stats;
    }

    /**
     * @return array<string, int>
     */
    private function importProducts(): array
    {
        $stats = $this->emptyStats() + ['sku_fixed' => 0];

        $manufacturers = LegacyManufacturer::query()->pluck('id', 'legacy_id');
        $categories = LegacyCategory::query()->pluck('id', 'legacy_id');
        $units = $this->db->table('ci_units')->pluck('name', 'id');
        $details = $this->db->table('ci_product_details')->where('language_id', self::LANG)->get()->keyBy('product_id');
        $defaults = $this->db->table('ci_product_defaults')->where('deleted', 0)->get()->keyBy('id');
        $images = $this->productImages();
        $params = $this->productParams();
        $labelIds = LegacyLabel::query()->pluck('id', 'legacy_id');
        $labels = $this->db->table('ci_product_labels')
            ->get(['product_id', 'label_id'])
            ->groupBy('product_id')
            ->map(fn (Collection $rows): array => $rows
                ->map(fn (object $row): ?int => $labelIds[$row->label_id] ?? null)
                ->filter()
                ->unique()
                ->values()
                ->all());
        $productCategories = $this->db->table('ci_products_categories')
            ->orderBy('sort')
            ->orderBy('category_id')
            ->get()
            ->groupBy('product_id');
        $seo = $this->seo('product');

        $usedSkus = [];
        $usedSefs = [];
        $mainVersionByProduct = []; // legacy product id => local id первой версии
        $seenVersions = [];

        DB::transaction(function () use (
            $defaults, $details, $units, $manufacturers, $categories, $images, $params, $labels,
            $productCategories, $seo, &$usedSkus, &$usedSefs, &$mainVersionByProduct, &$seenVersions, &$stats
        ): void {
            $versions = $this->db->table('ci_product_versions')->orderBy('product_id')->orderBy('id')->get();

            foreach ($versions as $version) {
                $default = $defaults[$version->product_id] ?? null;

                if ($default === null) {
                    $stats['skipped']++;

                    continue;
                }

                $detail = $details[$version->product_id] ?? null;
                $originalSku = trim((string) $version->product_number);
                $sku = $this->uniqueSku($this->normalizeSku($originalSku) ?: 'legacy-'.$version->id, $usedSkus);

                if ($sku !== $originalSku) {
                    $stats['sku_fixed']++;
                }

                $youtube = LegacyWebshop::clean($detail->youtube_link ?? $default->youtube_link);
                $productSeo = $seo[$version->product_id] ?? [];

                $product = $this->upsert(LegacyProduct::class, ['legacy_version_id' => (int) $version->id], [
                    'legacy_id' => (int) $version->product_id,
                    'sku' => $sku,
                    'sku_original' => $sku === $originalSku ? null : $originalSku,
                    'name' => $this->productName((string) (LegacyWebshop::clean($detail->translated_name ?? null) ?? $default->name), $originalSku),
                    'manufacturer_id' => $manufacturers[$default->manufacturer_id] ?? null,
                    'unit' => $units[$default->unit_id] ?? null,
                    'weight' => (float) $default->weight > 0 ? (float) $default->weight : ((float) $version->weight > 0 ? (float) $version->weight : null),
                    'published' => (bool) $default->published,
                    'available' => (bool) $default->available,
                    'featured' => (bool) $default->featured,
                    'price_gross' => round((float) $version->price, 2),
                    'action_price_gross' => (float) $version->action_price > 0 ? round((float) $version->action_price, 2) : null,
                    'stock' => (float) $version->stock,
                    'reward' => (int) $version->reward,
                    'stock_info' => LegacyWebshop::clean($default->stock_info),
                    'shipping_time' => LegacyWebshop::clean($version->shipping_time),
                    'short_description' => $this->html($detail->middle_details ?? $default->middle_details)
                        ?? $this->html($detail->short_details ?? $default->short_details),
                    'long_description' => $this->html($detail->details ?? $default->details),
                    'youtube_link' => $youtube,
                    'sef_url' => $this->uniqueSef($this->sefUrl($productSeo['url'] ?? null), $sku, $usedSefs),
                    'meta_title' => $productSeo['title'] ?? null,
                    'meta_description' => $productSeo['description'] ?? null,
                    'meta_keywords' => $productSeo['keywords'] ?? null,
                    'images' => $images[$version->product_id] ?? [],
                    'params' => $params[$version->id] ?? $params['p'.$version->product_id] ?? [],
                    'legacy_created_at' => $default->created ? date('Y-m-d H:i:s', (int) $default->created) : null,
                ], $stats);

                $seenVersions[] = $product->id;
                $mainVersionByProduct[$version->product_id] ??= $product->id;

                // Категории: первая по sort — основная (base), остальные — альтернативные
                $sync = [];

                foreach (($productCategories[$version->product_id] ?? collect())->values() as $index => $link) {
                    $categoryId = $categories[$link->category_id] ?? null;

                    if ($categoryId !== null && ! isset($sync[$categoryId])) {
                        $sync[$categoryId] = ['is_base' => $sync === [], 'sort' => $index];
                    }
                }

                $this->syncPivot($product, 'categories', $sync, $stats);
                $this->syncPivot($product, 'stickers', array_fill_keys($labels[$version->product_id] ?? [], []), $stats);
            }

            // Сопутствующие товары (связи между товарами старого шопа → первая версия связанного товара)
            $related = $this->db->table('ci_product_attached_products')->get()->groupBy('product_id');

            foreach ($mainVersionByProduct as $legacyProductId => $localId) {
                $ids = ($related[$legacyProductId] ?? collect())
                    ->map(fn (object $link): ?int => $mainVersionByProduct[$link->attached_product_id] ?? null)
                    ->filter(fn (?int $id): bool => $id !== null && $id !== $localId)
                    ->unique()
                    ->values()
                    ->all();

                $this->syncPivot(LegacyProduct::query()->find($localId), 'relatedProducts', array_fill_keys($ids, []), $stats, relations: true);
            }
        });

        return $stats;
    }

    /**
     * Картинки товара: сначала основная (default), затем по id. Только опубликованные.
     *
     * @return array<int, array<int, array{url: string, alt: ?string, default: bool}>>
     */
    private function productImages(): array
    {
        return $this->db->table('ci_product_images')
            ->where('published', 1)
            ->orderByDesc('default')
            ->orderBy('id')
            ->get()
            ->groupBy('product_id')
            ->map(fn (Collection $rows, int $productId): array => $rows
                ->unique('filename')
                ->map(fn (object $image): array => [
                    'url' => self::SITE_URL.'/files/products/images/original/'.$productId.'/'.rawurlencode((string) $image->filename),
                    'alt' => LegacyWebshop::clean($image->alt),
                    'default' => (bool) $image->default,
                ])
                ->values()
                ->all())
            ->all();
    }

    /**
     * Характеристики: ключ — id версии (или "p{product_id}", если привязаны к товару).
     * Значение — текст (опция «Szövegmező») или название выбранной опции; несколько опций — через запятую.
     *
     * @return array<int|string, array<int, array{name: string, value: string}>>
     */
    private function productParams(): array
    {
        $attributeNames = $this->db->table('ci_attributes as a')
            ->leftJoin('ci_attributes_details as d', fn ($join) => $join->on('d.attribute_id', '=', 'a.id')->where('d.language_id', self::LANG))
            ->orderBy('a.order')
            ->get(['a.id', 'a.order', 'a.name', 'd.translated_name'])
            ->keyBy('id');
        $optionNames = $this->db->table('ci_attributes_options as o')
            ->leftJoin('ci_attributes_options_details as d', fn ($join) => $join->on('d.option_id', '=', 'o.id')->where('d.language_id', self::LANG))
            ->get(['o.id', 'o.unique_key', 'o.name', 'd.translated_name'])
            ->keyBy('id');

        $result = [];

        $rows = $this->db->table('ci_product_attributes')->get()
            ->groupBy(fn (object $row): string => ($row->product_version_id ?: 'p'.$row->product_id).'|'.$row->attributes_id);

        foreach ($rows as $group) {
            $first = $group->first();
            $attribute = $attributeNames[$first->attributes_id] ?? null;

            if ($attribute === null) {
                continue;
            }

            $values = $group->map(function (object $row) use ($optionNames): ?string {
                $option = $optionNames[$row->attributes_options_id] ?? null;

                if ($option === null || $option->unique_key === 'textinput') {
                    return LegacyWebshop::clean($row->attributes_options_value);
                }

                return LegacyWebshop::clean($option->translated_name) ?? LegacyWebshop::clean($option->name);
            })->filter()->unique()->values();

            if ($values->isEmpty()) {
                continue;
            }

            $key = $first->product_version_id ?: 'p'.$first->product_id;
            $result[$key][] = [
                'name' => trim((string) (LegacyWebshop::clean($attribute->translated_name) ?? $attribute->name)),
                'value' => $values->implode(', '),
                'order' => (int) $attribute->order,
            ];
        }

        foreach ($result as &$params) {
            usort($params, fn (array $a, array $b): int => $a['order'] <=> $b['order']);
            $params = array_map(fn (array $param): array => ['name' => $param['name'], 'value' => $param['value']], $params);
        }

        return $result;
    }

    /**
     * SEO старого шопа: url (ci_routes), title (ci_seos), description/keywords (ci_metas).
     *
     * @return array<int, array<string, string>>
     */
    private function seo(string $type): array
    {
        $result = [];

        foreach ($this->db->table('ci_routes')->where('type', $type)->where('language', self::LANG)->get(['id', 'url']) as $row) {
            if (($url = LegacyWebshop::clean($row->url)) !== null) {
                $result[$row->id]['url'] = $url;
            }
        }

        foreach ($this->db->table('ci_seos')->where('type', $type)->where('language', self::LANG)->get(['id', 'name', 'content']) as $row) {
            if (($value = LegacyWebshop::clean($row->content)) !== null) {
                $result[$row->id][$row->name] = $value;
            }
        }

        foreach ($this->db->table('ci_metas')->where('type', $type)->where('language', self::LANG)->get(['id', 'name', 'content']) as $row) {
            if (($value = LegacyWebshop::clean($row->content)) !== null) {
                $result[$row->id][$row->name] = $value;
            }
        }

        return $result;
    }

    /** UNAS: только латиница, цифры, "-" и "_", до 50 символов. */
    private function normalizeSku(string $sku): string
    {
        $sku = Str::ascii(trim($sku), 'hu');
        $sku = trim((string) preg_replace(['~[^A-Za-z0-9_-]+~', '~-{2,}~'], ['-', '-'], $sku), '-');

        return mb_substr($sku, 0, 50);
    }

    /**
     * @param  array<string, true>  $used
     */
    private function uniqueSku(string $sku, array &$used): string
    {
        $candidate = $sku;

        for ($i = 2; isset($used[strtolower($candidate)]); $i++) {
            $candidate = mb_substr($sku, 0, 50 - strlen("-{$i}"))."-{$i}";
        }

        $used[strtolower($candidate)] = true;

        return $candidate;
    }

    /**
     * Версии одного товара делят старый URL — второй и далее получают суффикс с артикулом.
     *
     * @param  array<string, true>  $used
     */
    private function uniqueSef(?string $sef, string $sku, array &$used): ?string
    {
        if ($sef === null) {
            return null;
        }

        if (isset($used[$sef])) {
            $sef = $this->sefUrl($sef.'-'.$sku);
        }

        $used[$sef] = true;

        return $sef;
    }

    /** В старом шопе к названию дописан артикул: "Termék neve / 28636". */
    private function productName(string $name, string $sku): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($sku !== '' && str_ends_with($name, ' / '.$sku)) {
            $name = rtrim(mb_substr($name, 0, mb_strlen($name) - mb_strlen(' / '.$sku)));
        }

        return $name;
    }

    /**
     * HTML-описание: пустое → null; относительные ссылки/картинки ("/files/editor/...") → абсолютные на старый сайт,
     * иначе на домене UNAS они не откроются.
     */
    private function html(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        if ($value === '' || (trim(strip_tags($value)) === '' && ! str_contains($value, '<img'))) {
            return null;
        }

        return (string) preg_replace('~\b(src|href)=(["\'])/(?!/)~i', '$1=$2'.self::SITE_URL.'/', $value);
    }

    private function sefUrl(?string $url): ?string
    {
        return LegacyWebshop::sefUrl($url);
    }

    /**
     * Создаёт/обновляет запись. У отправленной в UNAS записи при изменении данных сбрасывает статус.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $data
     * @param  array<string, int>  $stats
     * @return T
     */
    private function upsert(string $class, array $key, array $data, array &$stats): Model
    {
        $model = $class::query()->where($key)->first();

        if ($model === null) {
            $stats['created']++;

            return $class::query()->create($key + $data);
        }

        $model->fill($data);

        if (! $model->isDirty()) {
            $stats['unchanged']++;

            return $model;
        }

        $this->markChanged($model);
        $model->save();
        $stats['updated']++;

        return $model;
    }

    /**
     * @param  array<int, array<string, mixed>>  $sync
     * @param  array<string, int>  $stats
     */
    private function syncPivot(?LegacyProduct $product, string $relation, array $sync, array &$stats, bool $relations = false): void
    {
        if ($product === null) {
            return;
        }

        $changes = $product->{$relation}()->sync($sync);

        if (array_filter($changes) === []) {
            return;
        }

        // Изменились категории — нужна повторная полная отправка; изменились связи — только повторная отправка связей
        if ($relations) {
            $product->forceFill(['unas_relations_at' => null])->saveQuietly();
        } elseif ($product->unas_status === LegacyProduct::UNAS_UPLOADED) {
            $product->forceFill(['unas_status' => null])->saveQuietly();
        }
    }

    private function markChanged(Model $model): void
    {
        $changed = array_diff(array_keys($model->getDirty()), self::UNAS_FIELDS);

        if ($changed !== [] && $model->getAttribute('unas_status') === 'uploaded') {
            $model->setAttribute('unas_status', null);
        }
    }

    /**
     * @return array<string, int>
     */
    private function emptyStats(): array
    {
        return ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0];
    }
}
