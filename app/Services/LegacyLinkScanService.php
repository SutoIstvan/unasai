<?php

namespace App\Services;

use App\Models\LegacyCategory;
use App\Models\LegacyGallery;
use App\Models\LegacyLink;
use App\Models\LegacyLinkUsage;
use App\Models\LegacyNews;
use App\Models\LegacyPage;
use App\Models\LegacyProduct;
use App\Support\LegacyWebshop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Собирает ссылки на старый сайт из описаний товаров, категорий и текстов страниц в legacy_links / legacy_link_usages
 * и автоматически находит цель для ссылок на товары (/termek/…), категории (/termekek/…/c/ID) и страницы (/oldal/…).
 *
 * Повторный запуск обновляет таблицу; ручные настройки (target_url, unlink) сохраняются.
 */
class LegacyLinkScanService
{
    /**
     * @param  array<string, int>|null  $productRoutes  slug старого товара (lowercase) => ci_product_defaults.id; null — из MySQL (ci_routes)
     * @return array{links: int, created: int, removed: int, usages: int, statuses: array<string, int>}
     */
    public function scan(?array $productRoutes = null): array
    {
        $found = $this->collectLinks();
        $resolve = $this->targetResolver($productRoutes ?? $this->productRoutes());
        $stats = ['links' => count($found), 'created' => 0, 'removed' => 0, 'usages' => 0, 'statuses' => []];

        DB::transaction(function () use ($found, $resolve, &$stats): void {
            $existing = LegacyLink::query()->get()->keyBy('url_hash');
            $usages = [];
            $seen = [];

            LegacyLinkUsage::query()->delete();

            foreach ($found as $key => $sources) {
                $hash = LegacyLink::hashFor($key);
                $type = LegacyLinkRewriter::classify($key);
                $target = $resolve($type, $key);
                $link = $existing[$hash] ?? new LegacyLink(['url_hash' => $hash]);

                if (! $link->exists) {
                    $stats['created']++;
                }

                $link->fill([
                    'old_url' => $key,
                    'type' => $type,
                    'target_type' => $target?->getMorphClass(),
                    'target_id' => $target?->getKey(),
                    'usages_count' => array_sum(array_column($sources, 'occurrences')),
                ]);
                $link->setRelation('target', $target);
                $link->save();
                $seen[$hash] = true;

                foreach ($sources as $source) {
                    $usages[] = ['legacy_link_id' => $link->id] + $source;
                }
            }

            foreach (array_chunk($usages, 500) as $chunk) {
                LegacyLinkUsage::query()->insert($chunk);
            }

            $stats['usages'] = count($usages);

            // Ссылки, которых больше нет в описаниях: без ручных настроек — удаляем, с ними — оставляем с 0 использований
            foreach ($existing as $hash => $link) {
                if (isset($seen[$hash])) {
                    continue;
                }

                if ($link->target_url === null && ! $link->unlink) {
                    $link->delete();
                    $stats['removed']++;
                } else {
                    $link->forceFill(['usages_count' => 0])->save();
                }
            }
        });

        $stats['statuses'] = LegacyLink::query()->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status')->all();

        return $stats;
    }

    /** Пересчитать статусы (например, после загрузки товаров в UNAS). */
    public function refreshStatuses(): int
    {
        $changed = 0;

        LegacyLink::query()->with('target')->chunkById(500, function (Collection $links) use (&$changed): void {
            foreach ($links as $link) {
                $status = $link->computeStatus();

                if ($status !== $link->status) {
                    $link->forceFill(['status' => $status])->saveQuietly();
                    $changed++;
                }
            }
        });

        return $changed;
    }

    /**
     * @return array<string, array<int, array{source_type: string, source_id: int, occurrences: int}>>
     */
    private function collectLinks(): array
    {
        $found = [];

        LegacyProduct::query()
            ->select(['id', 'legacy_id', 'short_description', 'long_description', 'attachments'])
            ->chunkById(500, function (Collection $products) use (&$found): void {
                foreach ($products as $product) {
                    $this->collect($found, LegacyLinkUsage::SOURCE_PRODUCT, $product->id, [$product->short_description, $product->long_description, $product->attachmentsHtml()]);
                }
            });

        LegacyCategory::query()
            ->where('depth', '>', 0)
            ->select(['id', 'short_description', 'description'])
            ->chunkById(500, function (Collection $categories) use (&$found): void {
                foreach ($categories as $category) {
                    $this->collect($found, LegacyLinkUsage::SOURCE_CATEGORY, $category->id, [$category->short_description, $category->description]);
                }
            });

        foreach (LegacyPage::query()->get(['id', 'content']) as $page) {
            $this->collect($found, LegacyLinkUsage::SOURCE_PAGE, $page->id, [$page->content]);
        }

        foreach (LegacyNews::query()->get(['id', 'teaser', 'body']) as $news) {
            $this->collect($found, LegacyLinkUsage::SOURCE_NEWS, $news->id, [$news->teaser, $news->body]);
        }

        // Картинки галерей тоже как ссылки: так они загружаются в хранилище UNAS вместе с остальными файлами
        foreach (LegacyGallery::query()->get(['id', 'description', 'images']) as $gallery) {
            $this->collect($found, LegacyLinkUsage::SOURCE_GALLERY, $gallery->id, [$gallery->description, $gallery->imagesHtml()]);
        }

        ksort($found);

        return $found;
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $found
     * @param  array<int, ?string>  $htmls
     */
    private function collect(array &$found, string $sourceType, int $sourceId, array $htmls): void
    {
        $counts = [];

        foreach ($htmls as $html) {
            foreach (LegacyLinkRewriter::extract($html) as $key => $count) {
                $counts[$key] = ($counts[$key] ?? 0) + $count;
            }
        }

        foreach ($counts as $key => $count) {
            $found[$key][] = ['source_type' => $sourceType, 'source_id' => $sourceId, 'occurrences' => min($count, 65535)];
        }
    }

    /**
     * @param  array<string, int>  $productRoutes
     * @return callable(string, string): ?Model
     */
    private function targetResolver(array $productRoutes): callable
    {
        // unas_id нужен для статуса (цель уже в UNAS или ещё нет)
        $products = LegacyProduct::query()->orderBy('id')->get(['id', 'legacy_id', 'sku', 'sku_original', 'name', 'sef_url', 'unas_id']);
        $byLegacyId = [];
        $bySef = [];
        $bySku = [];

        // У товара с несколькими версиями ссылка ведёт на первую версию
        foreach ($products as $product) {
            $byLegacyId[$product->legacy_id] ??= $product;
            $bySef[$product->sef_url] ??= $product;
            $bySku[mb_strtolower($product->sku)] ??= $product;

            if ($product->sku_original) {
                $bySku[mb_strtolower($product->sku_original)] ??= $product;
            }
        }

        $categories = LegacyCategory::query()->where('depth', '>', 0)->get(['id', 'legacy_id', 'name', 'sef_url', 'unas_id'])->keyBy('legacy_id');
        $pages = LegacyPage::query()->whereNotNull('sef_url')->get(['id', 'title', 'sef_url', 'unas_page_id'])->keyBy('sef_url');
        $news = LegacyNews::query()->get(['id', 'legacy_id', 'title', 'sef_url', 'unas_content_id']);
        $newsById = $news->keyBy('legacy_id');
        $newsBySef = $news->whereNotNull('sef_url')->keyBy('sef_url');
        $galleries = LegacyGallery::query()->get(['id', 'legacy_id', 'title', 'sef_url', 'unas_page_id'])->keyBy('legacy_id');

        return function (string $type, string $key) use ($productRoutes, $byLegacyId, $bySef, $bySku, $categories, $pages, $newsById, $newsBySef, $galleries): ?Model {
            $path = explode('?', $key, 2)[0];

            if ($type === LegacyLink::TYPE_CATEGORY) {
                return preg_match('~/c/(\d+)$~', $path, $match) ? $categories[(int) $match[1]] ?? null : null;
            }

            // /hir/{id}/{slug}; список /hirek — без цели (ведёт на страницу «Hírek», см. LegacyLink::autoUrl)
            if ($type === LegacyLink::TYPE_NEWS) {
                if (preg_match('~^/hir/(\d+)(?:/([^/]+))?$~i', $path, $match)) {
                    return $newsById[(int) $match[1]] ?? (isset($match[2]) ? $newsBySef[LegacyWebshop::sefUrl($match[2])] ?? null : null);
                }

                return null;
            }

            // /kepgaleria/{id}/{slug}; список /kepgaleria — без цели (страница «Képgaléria», см. LegacyLink::autoUrl)
            if ($type === LegacyLink::TYPE_GALLERY) {
                return preg_match('~^/kepgaleria/(\d+)(?:/|$)~i', $path, $match) ? $galleries[(int) $match[1]] ?? null : null;
            }

            if ($type === LegacyLink::TYPE_PAGE) {
                $sef = LegacyWebshop::sefUrl(substr($path, strlen('/oldal/')));

                return $sef === null ? null : $pages[$sef] ?? null;
            }

            if ($type !== LegacyLink::TYPE_PRODUCT) {
                return null;
            }

            $slug = trim(mb_strtolower(substr($path, strlen('/termek/'))), '-');

            // 1. Маршрут старого сайта (ci_routes) → товар
            if (isset($productRoutes[$slug]) && isset($byLegacyId[$productRoutes[$slug]])) {
                return $byLegacyId[$productRoutes[$slug]];
            }

            // 2. Тот же SEO-URL
            if (($sef = LegacyWebshop::sefUrl($slug)) !== null && isset($bySef[$sef])) {
                return $bySef[$sef];
            }

            // 3. Артикул в конце старого URL ("…-tolevegozteto-50532"), товар мог быть переименован
            $parts = explode('-', $slug);

            for ($length = 1; $length <= min(3, count($parts)); $length++) {
                $candidate = implode('-', array_slice($parts, -$length));

                if (preg_match('~\d~', $candidate) && isset($bySku[$candidate])) {
                    return $bySku[$candidate];
                }
            }

            return null;
        };
    }

    /**
     * @return array<string, int>
     */
    private function productRoutes(): array
    {
        try {
            return DB::connection('florapack')->table('ci_routes')
                ->where('type', 'product')
                ->where('language', 1)
                ->get(['id', 'url'])
                ->mapWithKeys(fn (object $route): array => [trim(mb_strtolower(trim((string) $route->url)), '-') => (int) $route->id])
                ->all();
        } catch (Throwable) {
            return []; // MySQL недоступен — ищем по SEO-URL и артикулу
        }
    }
}
