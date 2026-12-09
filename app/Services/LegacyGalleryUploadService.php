<?php

namespace App\Services;

use App\Exceptions\UnasApiException;
use App\Jobs\UploadLegacyGalleriesToUnas;
use App\Models\LegacyGallery;
use App\Models\LegacyLink;
use Illuminate\Support\Collection;

/**
 * Перенос галерей старого сайта в UNAS:
 *  - раздел «Képgaléria» (/kepgaleria) создаётся при первой загрузке; в нём блок со списком галерей (обложка + название);
 *  - каждая галерея — подстраница раздела с SEO-URL старой галереи: блок описания (normal, ссылки заменены)
 *    и блок «Képgaléria» (image_gallery) с картинками из хранилища UNAS (подпись = alt старого сайта).
 *
 * Картинки должны быть заранее загружены в хранилище (Linkek → fájlok feltöltése; папка «galeria»).
 */
class LegacyGalleryUploadService
{
    private const BATCH = 10;

    public function __construct(
        private readonly UnasApiClient $client,
        private readonly LegacyLinkRewriter $links,
    ) {}

    /**
     * @param  array<int, int>  $ids
     * @return array{galleries: int}
     */
    public function dispatch(array $ids): array
    {
        $ids = LegacyGallery::query()
            ->whereKey($ids)
            ->where(fn ($q) => $q->whereNull('unas_status')->orWhere('unas_status', '!=', LegacyGallery::UNAS_QUEUED))
            ->pluck('id');

        if ($ids->isEmpty()) {
            return ['galleries' => 0];
        }

        LegacyGallery::query()->whereKey($ids)->update(['unas_status' => LegacyGallery::UNAS_QUEUED, 'unas_error' => null]);
        UploadLegacyGalleriesToUnas::dispatch();

        return ['galleries' => $ids->count()];
    }

    /**
     * Повторно отправляет загруженные галереи, у которых описание (после замены ссылок) или картинки изменились.
     *
     * @param  array<int, int>|null  $ids  null — все загруженные
     * @return array{galleries: int}
     */
    public function dispatchChangedDescriptions(?array $ids = null): array
    {
        $this->links->flush();
        $changed = LegacyGallery::query()
            ->whereNotNull('unas_page_id')
            ->when($ids !== null, fn ($q) => $q->whereKey($ids))
            ->get()
            ->filter(fn (LegacyGallery $gallery): bool => $this->descriptionHash($gallery) !== $gallery->unas_description_hash)
            ->modelKeys();

        return $changed === [] ? ['galleries' => 0] : $this->dispatch($changed);
    }

    /** Отправляет все галереи в статусе «в очереди». UnasRateLimitException пробрасывается. */
    public function uploadQueued(): void
    {
        $this->links->flush();

        $galleries = LegacyGallery::query()->where('unas_status', LegacyGallery::UNAS_QUEUED)->orderBy('legacy_id')->get();

        if ($galleries->isEmpty()) {
            return;
        }

        $ready = collect();

        foreach ($galleries as $gallery) {
            $missing = $this->images($gallery)['missing'];

            if ($missing > 0) {
                $this->markError($gallery, "{$missing} kép még nincs a UNAS tárhelyen. Töltsd fel a fájlokat a Linkek oldalon (Hol szerepel: Galériákban), majd próbáld újra.");
            } else {
                $ready->push($gallery);
            }
        }

        if ($ready->isEmpty()) {
            return;
        }

        $section = $this->section();

        foreach ($ready->chunk(self::BATCH) as $chunk) {
            $this->uploadChunk($chunk->values(), $section['id']);
        }

        $this->updateListing($section['content_id']);
    }

    public function description(LegacyGallery $gallery): ?string
    {
        return $this->links->prepare($gallery->description);
    }

    /**
     * Картинки галереи с URL в хранилище UNAS. Не найденные на старом сайте (404) пропускаются.
     *
     * @return array{images: array<int, array{url: string, alt: ?string}>, missing: int}
     */
    public function images(LegacyGallery $gallery): array
    {
        $keys = collect($gallery->images ?? [])->mapWithKeys(function (array $image): array {
            $normalized = LegacyLinkRewriter::normalize(LegacyGallery::encodePath($image['path']));

            return $normalized === null ? [] : [LegacyLink::hashFor($normalized['key']) => $image];
        });
        $links = LegacyLink::query()->whereIn('url_hash', $keys->keys()->all())->get(['url_hash', 'file_status', 'file_unas_url'])->keyBy('url_hash');
        $images = [];
        $missing = 0;

        foreach ($keys as $hash => $image) {
            $link = $links[$hash] ?? null;

            if ($link?->file_unas_url) {
                $images[] = ['url' => $link->file_unas_url, 'alt' => $this->caption($gallery, $image)];
            } elseif ($link?->file_status !== LegacyLink::FILE_NOT_FOUND) {
                $missing++;
            }
        }

        return ['images' => $images, 'missing' => $missing];
    }

    /**
     * Подпись картинки: alt, если это не имя файла; иначе title; иначе название галереи.
     *
     * @param  array{path: string, alt?: ?string, title?: ?string}  $image
     */
    private function caption(LegacyGallery $gallery, array $image): string
    {
        foreach ([$image['alt'] ?? null, $image['title'] ?? null] as $text) {
            $text = trim((string) $text);

            if ($text !== '' && ! preg_match('~\.(jpe?g|png|gif|webp)$~i', $text)) {
                return mb_substr($text, 0, 250);
            }
        }

        return $gallery->title;
    }

    public function descriptionHash(LegacyGallery $gallery): string
    {
        return md5((string) json_encode([$this->description($gallery), $this->images($gallery)['images']]));
    }

    /**
     * @return array<string, mixed>
     */
    public function descriptionPayload(LegacyGallery $gallery): array
    {
        return [
            'Action' => $gallery->unas_content_id ? 'modify' : 'add',
            'Id' => $gallery->unas_content_id,
            'Lang' => 'hu',
            'Title' => $gallery->title,
            'Type' => 'normal',
            'Published' => $gallery->active ? 'yes' : 'no',
            'NormalContent' => ['Text' => $this->description($gallery), 'ContentIsHtml' => 'yes'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function galleryPayload(LegacyGallery $gallery): array
    {
        return [
            'Action' => $gallery->unas_gallery_content_id ? 'modify' : 'add',
            'Id' => $gallery->unas_gallery_content_id,
            'Lang' => 'hu',
            'Title' => $gallery->title.' - képek',
            'Type' => 'image_gallery',
            'Published' => $gallery->active ? 'yes' : 'no',
            'ImageGalleryContent' => [
                'GalleryType' => 'table',
                'Images' => ['Image' => array_map(
                    // Тег именно «URL»; картинка — полный URL файла из КОРНЯ хранилища (файлы из папок UNAS отклоняет)
                    fn (array $image): array => ['URL' => $image['url'], 'AltName' => $image['alt']],
                    $this->images($gallery)['images'],
                )],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function pagePayload(LegacyGallery $gallery, int $parentId): array
    {
        $contents = array_values(array_filter([$gallery->unas_content_id, $gallery->unas_gallery_content_id]));

        return [
            'Action' => $gallery->unas_page_id ? 'modify' : 'add',
            'Id' => $gallery->unas_page_id,
            'Lang' => 'hu',
            'Name' => $gallery->title,
            'Title' => $gallery->title,
            'Parent' => $parentId,
            'Reg' => 'no',
            'Menu' => $gallery->active ? 'yes' : 'no',
            'Target' => 'self',
            'Main' => 'no',
            'Type' => 'normal',
            'SefUrl' => $gallery->sef_url,
            'Meta' => [
                'Title' => $gallery->meta_title,
                'Description' => $gallery->meta_description,
                'Keywords' => $gallery->meta_keywords,
            ],
            'Contents' => ['Content' => array_map(fn ($id): array => ['Id' => (int) $id], $contents)],
        ];
    }

    /** HTML раздела «Képgaléria»: плитки загруженных активных галерей. */
    public function listingHtml(): string
    {
        $tiles = LegacyGallery::query()
            ->where('active', true)
            ->whereNotNull('unas_page_id')
            ->orderBy('legacy_id')
            ->get()
            ->map(function (LegacyGallery $gallery): string {
                $cover = $this->images($gallery)['images'][0] ?? null;
                $image = $cover === null ? '' : '<img src="'.e($cover['url']).'" alt="'.e($gallery->title).'" style="width:100%;height:200px;object-fit:cover;border-radius:4px;">';

                return '<a href="/'.e($gallery->sef_url).'" style="display:block;width:280px;max-width:100%;text-decoration:none;">'
                    .$image.'<h3 style="margin:8px 0 0;font-size:1.1rem;">'.e($gallery->title).'</h3></a>';
            });

        return '<div style="display:flex;flex-wrap:wrap;gap:24px;">'.$tiles->implode('').'</div>';
    }

    /**
     * Раздел «Képgaléria»: находит по SEO-URL или создаёт (блок со списком + пункт меню).
     *
     * @return array{id: int, content_id: ?int}
     */
    private function section(): array
    {
        $sef = trim((string) config('services.unas.gallery_page_sef', 'kepgaleria'), '/');
        $name = (string) config('services.unas.gallery_page_name', 'Képgaléria');

        foreach ($this->client->listPages() as $page) {
            if ($page['sef_url'] !== null && strcasecmp(trim($page['sef_url'], '/'), $sef) === 0) {
                return ['id' => $page['id'], 'content_id' => $page['content_ids'][0] ?? null];
            }
        }

        $content = $this->client->setPageContentsTree([[
            'Action' => 'add',
            'Lang' => 'hu',
            'Title' => $name,
            'Type' => 'normal',
            'Published' => 'yes',
            'NormalContent' => ['Text' => '<p></p>', 'ContentIsHtml' => 'yes'],
        ]])[0];

        if ($content['status'] !== 'ok' || $content['id'] === null) {
            throw new UnasApiException("„{$name}” tartalmi elem: ".($content['error'] ?? 'a UNAS nem adott azonosítót.'));
        }

        $page = $this->client->setPagesTree([[
            'Action' => 'add',
            'Lang' => 'hu',
            'Name' => $name,
            'Title' => $name,
            'Parent' => 0,
            'Reg' => 'no',
            'Menu' => 'yes',
            'Target' => 'self',
            'Main' => 'no',
            'Type' => 'normal',
            'SefUrl' => $sef,
            'Contents' => ['Content' => [['Id' => $content['id']]]],
        ]])[0];

        if ($page['status'] !== 'ok' || $page['id'] === null) {
            throw new UnasApiException("„{$name}” oldal: ".($page['error'] ?? 'a UNAS nem adott azonosítót.'));
        }

        return ['id' => $page['id'], 'content_id' => $content['id']];
    }

    private function updateListing(?int $contentId): void
    {
        if ($contentId === null) {
            return;
        }

        $this->client->setPageContentsTree([[
            'Action' => 'modify',
            'Id' => $contentId,
            'Lang' => 'hu',
            'Title' => (string) config('services.unas.gallery_page_name', 'Képgaléria'),
            'Type' => 'normal',
            'NormalContent' => ['Text' => $this->listingHtml(), 'ContentIsHtml' => 'yes'],
        ]]);
    }

    /**
     * @param  Collection<int, LegacyGallery>  $galleries
     */
    private function uploadChunk(Collection $galleries, int $parentId): void
    {
        // 1. Блоки: описание (если есть) + картинки
        $payloads = [];
        $owners = [];

        foreach ($galleries as $index => $gallery) {
            if ($gallery->description !== null) {
                $payloads[] = $this->descriptionPayload($gallery);
                $owners[] = [$index, 'unas_content_id'];
            }

            $payloads[] = $this->galleryPayload($gallery);
            $owners[] = [$index, 'unas_gallery_content_id'];
        }

        $failed = [];

        foreach ($this->client->setPageContentsTree($payloads) as $position => $result) {
            [$index, $column] = $owners[$position];
            $gallery = $galleries[$index];
            $id = $result['id'] ?? $gallery->{$column};

            if ($result['status'] !== 'ok' || $id === null) {
                $failed[$index] = 'Tartalmi elem: '.($result['error'] ?? 'a UNAS nem adott azonosítót.');

                continue;
            }

            // ID сохраняем сразу: при повторе блок изменится, а не создастся заново
            $gallery->forceFill([$column => $id])->saveQuietly();
        }

        foreach ($failed as $index => $error) {
            $this->markError($galleries[$index], $error);
        }

        $ready = $galleries->reject(fn (LegacyGallery $gallery, int $index): bool => isset($failed[$index]))->values();

        if ($ready->isEmpty()) {
            return;
        }

        // 2. Страницы галерей под разделом
        $results = $this->client->setPagesTree($ready->map(fn (LegacyGallery $gallery): array => $this->pagePayload($gallery, $parentId))->all());

        foreach ($ready as $index => $gallery) {
            $result = $results[$index];

            if ($result['status'] !== 'ok') {
                $this->markError($gallery, 'Oldal: '.$result['error']);

                continue;
            }

            $gallery->forceFill([
                'unas_page_id' => $result['id'] ?? $gallery->unas_page_id,
                'unas_status' => LegacyGallery::UNAS_UPLOADED,
                'unas_error' => null,
                'unas_uploaded_at' => now(),
                'unas_description_hash' => $this->descriptionHash($gallery),
            ])->saveQuietly();
        }
    }

    private function markError(LegacyGallery $gallery, string $error): void
    {
        $gallery->forceFill(['unas_status' => LegacyGallery::UNAS_ERROR, 'unas_error' => mb_substr($error, 0, 2000)])->saveQuietly();
    }
}
