<?php

namespace App\Services;

use App\Jobs\UploadLegacyPagesToUnas;
use App\Models\LegacyPage;
use Illuminate\Support\Collection;

/**
 * Перенос тартальми страниц старого сайта в UNAS. Страница UNAS = два объекта:
 *  1. setPageContent — блок текста (тип normal, HTML со ссылками, заменёнными по legacy_links);
 *  2. setPage — пункт меню с названием, SEO-URL (как на старом сайте) и мета, в котором лежит этот блок.
 *
 * Главная страница старого сайта не переносится. Неактивные страницы — блок не опубликован, в меню не показываются.
 */
class LegacyPageUploadService
{
    private const BATCH = 20;

    public function __construct(
        private readonly UnasApiClient $client,
        private readonly LegacyLinkRewriter $links,
    ) {}

    /**
     * @param  array<int, int>  $ids
     * @return array{pages: int}
     */
    public function dispatch(array $ids): array
    {
        $ids = LegacyPage::query()
            ->whereKey($ids)
            ->where('front_page', false)
            ->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', LegacyPage::UNAS_QUEUED))
            ->pluck('id');

        if ($ids->isEmpty()) {
            return ['pages' => 0];
        }

        LegacyPage::query()->whereKey($ids)->update(['unas_status' => LegacyPage::UNAS_QUEUED, 'unas_error' => null]);
        UploadLegacyPagesToUnas::dispatch();

        return ['pages' => $ids->count()];
    }

    /**
     * Повторно отправляет загруженные страницы, у которых текст после замены ссылок изменился.
     *
     * @param  array<int, int>|null  $ids  null — все загруженные
     * @return array{pages: int}
     */
    public function dispatchChangedDescriptions(?array $ids = null): array
    {
        $this->links->flush();
        $changed = [];

        $pages = LegacyPage::query()
            ->whereNotNull('unas_page_id')
            ->when($ids !== null, fn ($q) => $q->whereKey($ids))
            ->get(['id', 'content', 'unas_description_hash']);

        foreach ($pages as $page) {
            if ($this->descriptionHash($page) !== $page->unas_description_hash) {
                $changed[] = $page->id;
            }
        }

        return $changed === [] ? ['pages' => 0] : $this->dispatch($changed);
    }

    /** Отправляет все страницы в статусе «в очереди». UnasRateLimitException пробрасывается. */
    public function uploadQueued(): void
    {
        $this->links->flush();

        $pages = LegacyPage::query()->where('unas_status', LegacyPage::UNAS_QUEUED)->orderBy('id')->get();

        foreach ($pages->chunk(self::BATCH) as $chunk) {
            $this->uploadChunk($chunk->values());
        }
    }

    public function content(LegacyPage $page): ?string
    {
        return $this->links->rewrite($page->content);
    }

    public function descriptionHash(LegacyPage $page): string
    {
        return md5((string) json_encode($this->content($page)));
    }

    /**
     * @return array<string, mixed>
     */
    public function contentPayload(LegacyPage $page): array
    {
        return [
            'Action' => $page->unas_content_id ? 'modify' : 'add',
            'Id' => $page->unas_content_id,
            'Lang' => 'hu',
            'Title' => $page->title,
            'Type' => 'normal',
            'Published' => $page->active ? 'yes' : 'no',
            'NormalContent' => [
                'Text' => $this->content($page) ?? '<p></p>',
                'ContentIsHtml' => 'yes',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function pagePayload(LegacyPage $page): array
    {
        return [
            'Action' => $page->unas_page_id ? 'modify' : 'add',
            'Id' => $page->unas_page_id,
            'Lang' => 'hu',
            'Name' => $page->menuName(),
            'Title' => $page->title,
            'Parent' => 0,
            'Reg' => 'no',
            'Menu' => $page->active && $page->menu ? 'yes' : 'no',
            'Target' => 'self',
            'Main' => 'no',
            'Type' => 'normal',
            'SefUrl' => $page->sef_url,
            'Meta' => [
                'Title' => $page->meta_title,
                'Description' => $page->meta_description,
                'Keywords' => $page->meta_keywords,
            ],
            'Contents' => ['Content' => [['Id' => (int) $page->unas_content_id]]],
        ];
    }

    /**
     * @param  Collection<int, LegacyPage>  $pages
     */
    private function uploadChunk(Collection $pages): void
    {
        // 1. Блоки текста
        $results = $this->client->setPageContentsTree($pages->map(fn (LegacyPage $page): array => $this->contentPayload($page))->all());
        $ready = collect();

        foreach ($pages as $index => $page) {
            $result = $results[$index];
            $contentId = $result['id'] ?? $page->unas_content_id;

            if ($result['status'] !== 'ok' || $contentId === null) {
                $this->markError($page, 'Tartalmi elem: '.($result['error'] ?? 'a UNAS nem adott azonosítót.'));

                continue;
            }

            // ID блока сохраняем сразу: если setPage не пройдёт, при повторе блок изменится, а не создастся заново
            $page->forceFill(['unas_content_id' => $contentId])->saveQuietly();
            $ready->push($page);
        }

        if ($ready->isEmpty()) {
            return;
        }

        // 2. Страницы (пункты меню) с этими блоками
        $results = $this->client->setPagesTree($ready->map(fn (LegacyPage $page): array => $this->pagePayload($page))->all());

        foreach ($ready as $index => $page) {
            $result = $results[$index];

            if ($result['status'] !== 'ok') {
                $this->markError($page, 'Oldal: '.$result['error']);

                continue;
            }

            $page->forceFill([
                'unas_page_id' => $result['id'] ?? $page->unas_page_id,
                'unas_status' => LegacyPage::UNAS_UPLOADED,
                'unas_error' => null,
                'unas_uploaded_at' => now(),
                'unas_description_hash' => $this->descriptionHash($page),
            ])->saveQuietly();
        }
    }

    private function markError(LegacyPage $page, string $error): void
    {
        $page->forceFill(['unas_status' => LegacyPage::UNAS_ERROR, 'unas_error' => mb_substr($error, 0, 2000)])->saveQuietly();
    }
}
