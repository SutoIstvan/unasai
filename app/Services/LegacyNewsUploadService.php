<?php

namespace App\Services;

use App\Jobs\UploadLegacyNewsToUnas;
use App\Models\LegacyNews;
use Illuminate\Support\Collection;

/**
 * Перенос новостей старого сайта в блог UNAS:
 *  1. setPageContent — запись блога (тип blog): заголовок, вводный текст, текст (ссылки заменены по legacy_links),
 *     дата публикации как на старом сайте, SEO-URL старой новости, мета, первая картинка из UNAS-хранилища — обложка;
 *  2. setPage — новые записи добавляются в список блоков страницы «Hírek» (существующие блоки страницы сохраняются).
 */
class LegacyNewsUploadService
{
    private const BATCH = 20;

    public function __construct(
        private readonly UnasApiClient $client,
        private readonly LegacyLinkRewriter $links,
    ) {}

    /**
     * @param  array<int, int>  $ids
     * @return array{news: int}
     */
    public function dispatch(array $ids): array
    {
        $ids = LegacyNews::query()
            ->whereKey($ids)
            ->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', LegacyNews::UNAS_QUEUED))
            ->pluck('id');

        if ($ids->isEmpty()) {
            return ['news' => 0];
        }

        LegacyNews::query()->whereKey($ids)->update(['unas_status' => LegacyNews::UNAS_QUEUED, 'unas_error' => null]);
        UploadLegacyNewsToUnas::dispatch();

        return ['news' => $ids->count()];
    }

    /**
     * Повторно отправляет загруженные новости, у которых текст после замены ссылок изменился.
     *
     * @param  array<int, int>|null  $ids  null — все загруженные
     * @return array{news: int}
     */
    public function dispatchChangedDescriptions(?array $ids = null): array
    {
        $this->links->flush();
        $changed = [];

        $items = LegacyNews::query()
            ->whereNotNull('unas_content_id')
            ->when($ids !== null, fn ($q) => $q->whereKey($ids))
            ->get(['id', 'teaser', 'body', 'unas_description_hash']);

        foreach ($items as $news) {
            if ($this->descriptionHash($news) !== $news->unas_description_hash) {
                $changed[] = $news->id;
            }
        }

        return $changed === [] ? ['news' => 0] : $this->dispatch($changed);
    }

    /** Отправляет все новости в статусе «в очереди». UnasRateLimitException пробрасывается. */
    public function uploadQueued(): void
    {
        $this->links->flush();

        $items = LegacyNews::query()->where('unas_status', LegacyNews::UNAS_QUEUED)->orderBy('published_at')->orderBy('id')->get();

        if ($items->isEmpty()) {
            return;
        }

        $page = $this->newsPage();

        if ($page === null) {
            $sef = config('services.unas.news_page_sef', 'hirek');
            $items->each(fn (LegacyNews $news) => $this->markError($news, "A UNAS-ban nincs „/{$sef}” SEO URL-ű oldal (blog), ahová a hírek kerülnek."));

            return;
        }

        foreach ($items->chunk(self::BATCH) as $chunk) {
            $this->uploadChunk($chunk->values(), $page);
        }
    }

    /**
     * @return array{teaser: ?string, body: ?string}
     */
    public function texts(LegacyNews $news): array
    {
        return ['teaser' => $this->links->prepare($news->teaser), 'body' => $this->links->prepare($news->body)];
    }

    public function descriptionHash(LegacyNews $news): string
    {
        return md5((string) json_encode($this->texts($news)));
    }

    /** Первая картинка текста, уже лежащая в хранилище UNAS, — обложка записи в списке блога. */
    public function leadImage(LegacyNews $news): ?string
    {
        foreach ($this->texts($news) as $html) {
            preg_match_all('~<img\b[^>]*?\bsrc\s*=\s*(["\'])(.*?)\1~is', (string) $html, $matches);

            foreach ($matches[2] as $src) {
                $src = html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if (str_contains($src, '/shop_ordered/') && preg_match('~\.(jpe?g|png|webp)$~i', $src)) {
                    return $src;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function contentPayload(LegacyNews $news): array
    {
        $texts = $this->texts($news);
        $lead = $texts['teaser'] ?? '<p>'.e($news->title).'</p>';

        return [
            'Action' => $news->unas_content_id ? 'modify' : 'add',
            'Id' => $news->unas_content_id,
            'Lang' => 'hu',
            'Title' => $news->title,
            'Type' => 'blog',
            'Author' => ['Name' => config('services.unas.news_author')],
            'Published' => $news->published ? 'yes' : 'no',
            'SefUrl' => $news->sef_url,
            'Image' => ['Lead' => $this->leadImage($news)],
            'Meta' => [
                'Title' => $news->meta_title,
                'Description' => $news->meta_description,
                'Keywords' => $news->meta_keywords,
            ],
            // UNAS ожидает время по Будапешту
            'Dates' => ['Publication' => $news->published_at?->copy()->setTimezone('Europe/Budapest')->format('Y.m.d H:i')],
            'BlogContent' => [
                'Lead' => $lead,
                'LeadIsHtml' => 'yes',
                'Text' => $texts['body'] ?? $lead,
                'ContentIsHtml' => 'yes',
            ],
        ];
    }

    /**
     * Страница-блог для новостей.
     *
     * @return array{id: int, name: string, type: string, sef_url: ?string, content_ids: array<int, int>}|null
     */
    private function newsPage(): ?array
    {
        $sef = trim((string) config('services.unas.news_page_sef', 'hirek'), '/');

        foreach ($this->client->listPages() as $page) {
            if ($page['sef_url'] !== null && strcasecmp(trim($page['sef_url'], '/'), $sef) === 0) {
                return $page;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, LegacyNews>  $items
     * @param  array{id: int, name: string, type: string, sef_url: ?string, content_ids: array<int, int>}  $page
     */
    private function uploadChunk(Collection $items, array &$page): void
    {
        // 1. Записи блога
        $results = $this->client->setPageContentsTree($items->map(fn (LegacyNews $news): array => $this->contentPayload($news))->all());
        $ready = collect();

        foreach ($items as $index => $news) {
            $result = $results[$index];
            $contentId = $result['id'] ?? $news->unas_content_id;

            if ($result['status'] !== 'ok' || $contentId === null) {
                $this->markError($news, 'Blogbejegyzés: '.($result['error'] ?? 'a UNAS nem adott azonosítót.'));

                continue;
            }

            // ID сохраняем сразу: при повторе запись изменится, а не создастся заново
            $news->forceFill(['unas_content_id' => $contentId])->saveQuietly();
            $ready->push($news);
        }

        if ($ready->isEmpty()) {
            return;
        }

        // 2. Привязка новых записей к странице «Hírek» (уже привязанные и чужие блоки остаются)
        $missing = $ready->pluck('unas_content_id')->map(fn ($id): int => (int) $id)->diff($page['content_ids'])->values()->all();

        if ($missing !== []) {
            $contentIds = array_values(array_unique([...$page['content_ids'], ...$missing]));
            // UNAS при modify требует Type (иначе «Empty Type»), остальные поля страницы не трогаем
            $result = $this->client->setPagesTree([[
                'Action' => 'modify',
                'Id' => $page['id'],
                'Lang' => 'hu',
                'Name' => $page['name'],
                'Type' => $page['type'],
                'Contents' => ['Content' => array_map(fn (int $id): array => ['Id' => $id], $contentIds)],
            ]])[0];

            if ($result['status'] !== 'ok') {
                $ready->each(fn (LegacyNews $news) => $this->markError($news, "„{$page['name']}” oldal: ".$result['error']));

                return;
            }

            $page['content_ids'] = $contentIds;
        }

        foreach ($ready as $news) {
            $news->forceFill([
                'unas_status' => LegacyNews::UNAS_UPLOADED,
                'unas_error' => null,
                'unas_uploaded_at' => now(),
                'unas_description_hash' => $this->descriptionHash($news),
            ])->saveQuietly();
        }
    }

    private function markError(LegacyNews $news, string $error): void
    {
        $news->forceFill(['unas_status' => LegacyNews::UNAS_ERROR, 'unas_error' => mb_substr($error, 0, 2000)])->saveQuietly();
    }
}
