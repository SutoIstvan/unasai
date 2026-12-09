<?php

namespace App\Services;

use App\Models\LegacyCategory;
use App\Models\LegacyGallery;
use App\Models\LegacyLink;
use App\Models\LegacyManufacturer;
use App\Models\LegacyNews;
use App\Models\LegacyPage;
use App\Models\LegacyProduct;
use App\Support\LegacyWebshop;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Список 301-переадресаций «старый адрес florapack.hu → новый адрес в UNAS»
 * для импорта в UNAS (Marketing → Keresőoptimalizálás → URL kezelés → Átirányítás).
 *
 * Источники: SEO-адреса старого шопа (ci_routes), производители, служебные страницы
 * и все решения из таблицы «Linkek» (удалённые товары, переименованные страницы и т.п.).
 */
class LegacyRedirectExportService
{
    private const LANG = 1;

    /** Служебные страницы старого шопа → аналоги UNAS. */
    public const STATIC_REDIRECTS = [
        '/kosar' => '/shop_cart.php',
        '/regisztracio' => '/shop_reg.php',
        '/bejelentkezes' => '/shop_order_track.php',
        '/elfelejtett-jelszo' => '/shop_order_track.php',
        '/kedvenc-termekeim' => '/shop_order_track.php?tab=favourites',
        '/termekek/akcios' => '/shop_artspec.php?artspec=1',
        '/search' => '/shop_search.php',
        '/oldalterkep' => '/',
        '/termek/osszehasonlitas' => '/',
        '/termekek' => '/',
    ];

    /** Старые страницы без аналога в UNAS. */
    private const PAGE_FALLBACKS = [
        'kezdolap' => '/',
        'archiv' => 'news',
        'archiv-bejegyzesek' => 'news',
    ];

    /**
     * SEO-адреса старого шопа.
     *
     * @return Collection<int, object{type: string, id: int, url: string}>
     */
    public function routes(): Collection
    {
        return DB::connection('florapack')
            ->table('ci_routes')
            ->where('language', self::LANG)
            ->whereIn('type', ['product', 'category', 'page', 'news', 'gallery'])
            ->get(['type', 'id', 'url']);
    }

    /**
     * @param  iterable<object{type: string, id: int|string, url: string}>  $routes
     * @return array<int, array{old: string, new: string, type: string}>
     */
    public function rows(iterable $routes, bool $withFiles = false, ?string $oldHost = null): array
    {
        $rows = [];
        $add = function (string $old, ?string $new, string $type) use (&$rows): void {
            if ($new === null || $new === '' || $old === $new || isset($rows[$old])) {
                return;
            }

            $rows[$old] = ['old' => $old, 'new' => $new, 'type' => $type];
        };

        $routes = collect($routes)->map(fn (object $route): object => (object) ['type' => $route->type, 'id' => (int) $route->id, 'url' => trim((string) $route->url)])
            ->filter(fn (object $route): bool => $route->url !== '');
        $ids = fn (string $type): array => $routes->where('type', $type)->pluck('id')->unique()->all();

        $products = LegacyProduct::query()->whereIn('legacy_id', $ids('product'))->whereNotNull('unas_id')
            ->orderBy('id')->get(['legacy_id', 'sef_url'])->unique('legacy_id')->keyBy('legacy_id');
        $categories = LegacyCategory::query()->whereIn('legacy_id', $ids('category'))->whereNotNull('unas_id')->pluck('sef_url', 'legacy_id');
        $pages = LegacyPage::query()->whereIn('legacy_id', $ids('page'))->whereNotNull('unas_page_id')->pluck('sef_url', 'legacy_id');
        $news = LegacyNews::query()->whereIn('legacy_id', $ids('news'))->whereNotNull('unas_content_id')->pluck('sef_url', 'legacy_id');
        $galleries = LegacyGallery::query()->whereIn('legacy_id', $ids('gallery'))->whereNotNull('unas_page_id')->pluck('sef_url', 'legacy_id');

        foreach ($routes as $route) {
            match ($route->type) {
                'product' => $add('/termek/'.$route->url, self::path($products[$route->id]->sef_url ?? null), 'termék'),
                'category' => $add("/termekek/{$route->url}/c/{$route->id}", self::path($categories[$route->id] ?? null), 'kategória'),
                'page' => $add('/oldal/'.$route->url, self::path($pages[$route->id] ?? null) ?? self::pageFallback($route->url), 'oldal'),
                'news' => $add("/hir/{$route->id}/{$route->url}", self::path($news[$route->id] ?? null) ?? LegacyLink::newsPageUrl(), 'hír'),
                'gallery' => $add("/kepgaleria/{$route->id}/{$route->url}", self::path($galleries[$route->id] ?? null) ?? LegacyLink::galleryPageUrl(), 'galéria'),
                default => null,
            };
        }

        $add('/hir', LegacyLink::newsPageUrl(), 'hír');
        $add('/hirek', LegacyLink::newsPageUrl(), 'hír');
        $add('/kepgaleria', LegacyLink::galleryPageUrl(), 'galéria');

        // Решения из таблицы «Linkek»: удалённые товары, старые адреса страниц, производители…
        $links = LegacyLink::query()->with('target')->orderByDesc('usages_count')->get();

        foreach ($links as $link) {
            if ($link->type === LegacyLink::TYPE_FILE) {
                continue;
            }

            $new = $link->effectiveUrl();

            if ($new !== null && str_starts_with($new, '/')) {
                $add($link->old_url, $new, 'link');
            }
        }

        foreach ($this->manufacturers($links) as $old => $new) {
            $add($old, $new, 'gyártó');
        }

        foreach (self::STATIC_REDIRECTS as $old => $new) {
            $add($old, $new, 'rendszer');
        }

        if ($withFiles) {
            foreach ($links->where('type', LegacyLink::TYPE_FILE) as $link) {
                $add($link->old_url, $link->file_unas_url, 'fájl');
            }
        }

        $rows = array_values($rows);

        if ($oldHost !== null) {
            $oldHost = rtrim($oldHost, '/');
            $rows = array_map(fn (array $row): array => ['old' => $oldHost.$row['old']] + $row, $rows);
        }

        return $rows;
    }

    /**
     * /termekek/gyarto/{slug}/{id} → категория. Цель берётся из таблицы «Linkek» (по id производителя),
     * иначе — самая частая базовая категория его товаров (не глубже 2-го уровня).
     *
     * @param  Collection<int, LegacyLink>  $links
     * @return array<string, string>
     */
    private function manufacturers(Collection $links): array
    {
        $byId = [];

        foreach ($links as $link) {
            if (preg_match('~^/termekek/gyarto/[^/]+/(\d+)$~', $link->old_url, $match) && ($url = $link->effectiveUrl()) !== null) {
                $byId[(int) $match[1]] ??= $url;
            }
        }

        $result = [];

        foreach (LegacyManufacturer::query()->get(['id', 'legacy_id', 'name']) as $manufacturer) {
            $slug = LegacyWebshop::sefUrl($manufacturer->name);
            $target = $byId[$manufacturer->legacy_id] ?? $this->manufacturerCategory($manufacturer->id);

            if ($slug !== null && $target !== null) {
                $result["/termekek/gyarto/{$slug}/{$manufacturer->legacy_id}"] = $target;
            }
        }

        return $result;
    }

    private function manufacturerCategory(int $manufacturerId): ?string
    {
        $categoryId = DB::table('legacy_category_product as cp')
            ->join('legacy_products as p', 'p.id', '=', 'cp.legacy_product_id')
            ->join('legacy_categories as c', 'c.id', '=', 'cp.legacy_category_id')
            ->where('p.manufacturer_id', $manufacturerId)
            ->where('cp.is_base', true)
            ->whereNotNull('c.unas_id')
            ->groupBy('cp.legacy_category_id')
            ->orderByRaw('count(*) desc')
            ->value('cp.legacy_category_id');

        $category = $categoryId === null ? null : LegacyCategory::query()->find($categoryId);

        while ($category !== null && $category->depth > 2 && $category->parent_id !== null) {
            $parent = LegacyCategory::query()->find($category->parent_id);

            if ($parent === null || $parent->unas_id === null) {
                break;
            }

            $category = $parent;
        }

        return self::path($category?->sef_url);
    }

    private static function pageFallback(string $url): ?string
    {
        $fallback = self::PAGE_FALLBACKS[$url] ?? null;

        return $fallback === 'news' ? LegacyLink::newsPageUrl() : $fallback;
    }

    private static function path(?string $sef): ?string
    {
        return $sef === null || $sef === '' ? null : '/'.ltrim($sef, '/');
    }
}
