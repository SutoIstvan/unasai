<?php

namespace App\Services;

use App\Models\LegacyCategory;
use App\Models\LegacyGallery;
use App\Models\LegacyLink;
use App\Models\LegacyNews;
use App\Models\LegacyPage;
use App\Models\LegacyProduct;
use App\Support\LegacyHtmlNormalizer;
use Illuminate\Support\Collection;

/**
 * Ссылки на старый сайт (www.florapack.hu) в HTML-описаниях: разбор и замена по таблице legacy_links.
 * Внешние ссылки, mailto:, javascript: и т.п. не трогаются.
 */
class LegacyLinkRewriter
{
    /** href="…" / src="…" (но не data-src) */
    private const ATTRIBUTE_PATTERN = '~(?<![\w-])(href|src)(\s*=\s*)(["\'])(.*?)\3~is';

    /** @var Collection<string, LegacyLink>|null url_hash => ссылка (кэш на время задачи) */
    private ?Collection $links = null;

    /**
     * Ссылка на старый сайт → нормализованный путь ("/oldal/xyz", query сохраняется) и якорь.
     * null — внешняя/служебная ссылка, её не трогаем.
     *
     * @return array{key: string, fragment: string}|null
     */
    public static function normalize(string $url): ?array
    {
        $url = (string) preg_replace('~\s+~u', '', html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($url === '' || str_starts_with($url, '#')) {
            return null;
        }

        if (preg_match('~^(?:https?:)?//([^/?#]+)(.*)$~i', $url, $match)) {
            $host = strtolower((string) preg_replace('~:\d+$~', '', $match[1]));

            if (! preg_match('~^(?:www\.)?florapack\.hu$~', $host)) {
                return null;
            }

            $rest = $match[2];
        } elseif (preg_match('~^[a-z][a-z0-9+.-]*:~i', $url)) {
            return null; // mailto:, tel:, javascript:, data: …
        } else {
            $rest = $url;
        }

        // Битые относительные ссылки вида "/florapack.hu/files/…"
        $rest = (string) preg_replace('~^/?(?:www\.)?florapack\.hu(?=[/?#]|$)~i', '', $rest);

        if ($rest === '' || $rest[0] !== '/') {
            $rest = '/'.$rest;
        }

        $fragment = '';

        if (($position = strpos($rest, '#')) !== false) {
            $fragment = substr($rest, $position);
            $rest = substr($rest, 0, $position);
        }

        [$path, $query] = array_pad(explode('?', $rest, 2), 2, '');
        $path = (string) preg_replace('~/{2,}~', '/', rawurldecode($path));

        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        return ['key' => $path.($query !== '' ? '?'.$query : ''), 'fragment' => $fragment === '#' ? '' : $fragment];
    }

    public static function classify(string $key): string
    {
        $path = mb_strtolower(explode('?', $key, 2)[0]);

        return match (true) {
            (bool) preg_match('~^/termek/[^/]+$~', $path) => LegacyLink::TYPE_PRODUCT,
            (bool) preg_match('~^/termekek/.*/c/\d+$~', $path) => LegacyLink::TYPE_CATEGORY,
            str_starts_with($path, '/oldal/') => LegacyLink::TYPE_PAGE,
            $path === '/hirek' || str_starts_with($path, '/hirek/') || str_starts_with($path, '/hir/') => LegacyLink::TYPE_NEWS,
            $path === '/blog' || str_starts_with($path, '/blog/') => LegacyLink::TYPE_BLOG,
            str_starts_with($path, '/kepgaleria') => LegacyLink::TYPE_GALLERY,
            str_starts_with($path, '/files/'),
            str_starts_with($path, '/assets/'),
            str_starts_with($path, '/images/'),
            (bool) preg_match('~\.(jpe?g|png|gif|webp|svg|pdf|docx?|xlsx?|pptx?|zip|rar)$~', $path) => LegacyLink::TYPE_FILE,
            default => LegacyLink::TYPE_OTHER,
        };
    }

    /**
     * Все ссылки на старый сайт в HTML: нормализованный путь => сколько раз встречается.
     *
     * @return array<string, int>
     */
    public static function extract(?string $html): array
    {
        if ($html === null || $html === '') {
            return [];
        }

        preg_match_all(self::ATTRIBUTE_PATTERN, $html, $matches);
        $result = [];

        foreach ($matches[4] as $url) {
            if (($normalized = self::normalize($url)) !== null) {
                $result[$normalized['key']] = ($result[$normalized['key']] ?? 0) + 1;
            }
        }

        return $result;
    }

    /** Заменяет ссылки по таблице legacy_links. Ссылки без новой цели остаются как есть (или убираются — unlink). */
    public function rewrite(?string $html): ?string
    {
        if ($html === null || $html === '' || $this->links()->isEmpty()) {
            return $html;
        }

        // 1. unlink картинки (файла нет даже на старом сайте): <img src="старая"> убираем целиком
        $html = preg_replace_callback('~<img\b[^>]*>~is', function (array $match): string {
            if (preg_match(self::ATTRIBUTE_PATTERN, $match[0], $src) && strtolower($src[1]) === 'src') {
                if ($this->find($src[4])?->shouldUnlink()) {
                    return '';
                }
            }

            return $match[0];
        }, $html) ?? $html;

        // 2. unlink: <a href="старая">текст</a> → текст
        $html = preg_replace_callback('~<a\b([^>]*)>(.*?)</a>~is', function (array $match): string {
            if (preg_match(self::ATTRIBUTE_PATTERN, $match[1], $href) && strtolower($href[1]) === 'href') {
                $link = $this->find($href[4]);

                if ($link?->shouldUnlink()) {
                    return $match[2];
                }
            }

            return $match[0];
        }, $html) ?? $html;

        // 3. href/src → новый адрес
        return preg_replace_callback(self::ATTRIBUTE_PATTERN, function (array $match): string {
            $normalized = self::normalize($match[4]);
            $url = $normalized === null ? null : $this->find($match[4])?->effectiveUrl();

            if ($url === null) {
                return $match[0];
            }

            if ($normalized['fragment'] !== '' && ! str_contains($url, '#')) {
                $url .= $normalized['fragment'];
            }

            return $match[1].$match[2].$match[3].htmlspecialchars($url, ENT_QUOTES | ENT_HTML5, 'UTF-8', false).$match[3];
        }, $html) ?? $html;
    }

    /** HTML для отправки в UNAS: ссылки заменены, разметка почищена (LegacyHtmlNormalizer). */
    public function prepare(?string $html): ?string
    {
        return LegacyHtmlNormalizer::normalize($this->rewrite($html));
    }

    /** Сбросить кэш (после изменения таблицы ссылок или загрузки товаров). */
    public function flush(): void
    {
        $this->links = null;
    }

    private function find(string $url): ?LegacyLink
    {
        $normalized = self::normalize($url);

        return $normalized === null ? null : $this->links()->get(LegacyLink::hashFor($normalized['key']));
    }

    /**
     * Все ссылки с «лёгкими» целями (только id, unas_id, sef_url — без описаний и картинок).
     *
     * @return Collection<string, LegacyLink>
     */
    private function links(): Collection
    {
        if ($this->links !== null) {
            return $this->links;
        }

        $links = LegacyLink::query()->get(['id', 'url_hash', 'old_url', 'type', 'target_type', 'target_id', 'target_url', 'unlink', 'file_unas_url']);
        $targets = [
            LegacyProduct::class => LegacyProduct::query()
                ->whereKey($links->where('target_type', LegacyProduct::class)->pluck('target_id')->unique()->all())
                ->get(['id', 'unas_id', 'sef_url'])
                ->keyBy('id'),
            LegacyCategory::class => LegacyCategory::query()
                ->whereKey($links->where('target_type', LegacyCategory::class)->pluck('target_id')->unique()->all())
                ->get(['id', 'unas_id', 'sef_url'])
                ->keyBy('id'),
            LegacyPage::class => LegacyPage::query()
                ->whereKey($links->where('target_type', LegacyPage::class)->pluck('target_id')->unique()->all())
                ->get(['id', 'unas_page_id', 'sef_url'])
                ->keyBy('id'),
            LegacyNews::class => LegacyNews::query()
                ->whereKey($links->where('target_type', LegacyNews::class)->pluck('target_id')->unique()->all())
                ->get(['id', 'unas_content_id', 'sef_url'])
                ->keyBy('id'),
            LegacyGallery::class => LegacyGallery::query()
                ->whereKey($links->where('target_type', LegacyGallery::class)->pluck('target_id')->unique()->all())
                ->get(['id', 'unas_page_id', 'sef_url'])
                ->keyBy('id'),
        ];

        foreach ($links as $link) {
            $link->setRelation('target', $targets[$link->target_type][$link->target_id] ?? null);
        }

        return $this->links = $links->keyBy('url_hash');
    }
}
