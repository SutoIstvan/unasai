<?php

namespace App\Services;

use App\Exceptions\UnasRateLimitException;
use App\Jobs\UploadLegacyFilesToUnas;
use App\Models\LegacyLink;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Перенос файлов, на которые ссылаются описания (/files/…, /assets/…), в хранилище UNAS (setStorage).
 * UNAS сам скачивает файл со старого сайта — поэтому это нужно сделать, пока старый сайт работает.
 *
 * Раскладка в Fájlkezelő (одна папка на группу, подпапки старого сайта — в имени файла):
 *   /files/editor/images/Logok/a.jpg         → images/Logok-a.jpg
 *   /files/editor/files/a.jpg                → files/a.jpg
 *   /files/products/files/96/a.pdf           → termek-fajlok/96-a.pdf
 *   /files/products/images/original/12/a.jpg → termek-kepek/12-a.jpg (и /assets/cache/… — из оригинала)
 */
class LegacyFileUploadService
{
    private const FOLDERS = [
        '/files/editor/images/' => 'images',
        '/files/editor/files/' => 'files',
        '/files/pdf/' => 'pdf',
        '/files/products/files/' => 'termek-fajlok',
        '/files/products/images/original/' => 'termek-kepek',
    ];

    /**
     * Файлы, которые кладутся в корень хранилища (с префиксом в имени): блок «Képgaléria» в UNAS
     * принимает только картинки из корня, на файлы из папок отвечает «Invalid GalleryImage».
     */
    private const ROOT_PREFIXES = [
        '/files/galleries/images/original/' => 'galeria-',
    ];

    /** База URL хранилища UNAS ('' — ещё неизвестна, null — не определяли). */
    private ?string $storageBaseUrl = null;

    public function __construct(private readonly UnasApiClient $client) {}

    /** Максимальный размер файла для загрузки (МБ), больше — пропускается. */
    public static function maxBytes(): int
    {
        return max(1, (int) config('services.unas.legacy_file_max_mb', 20)) * 1024 * 1024;
    }

    /** @return Builder<LegacyLink> */
    public static function query(): Builder
    {
        return LegacyLink::query()->where('type', LegacyLink::TYPE_FILE);
    }

    /** Папка хранилища по пути файла ("" — корень). */
    private static function folderOf(string $path): string
    {
        $folder = dirname($path);

        return $folder === '.' ? '' : $folder;
    }

    /**
     * Откуда UNAS скачает файл. Уменьшенные копии /assets/cache/images/products/{размер}/{id}/x.jpg — берём оригинал.
     */
    public static function sourceUrl(LegacyLink $link): string
    {
        if (preg_match('~^/assets/cache/images/products/[^/]+/(\d+)/(.+)$~', (string) $link->old_url, $match)) {
            return 'https://www.florapack.hu/files/products/images/original/'.$match[1].'/'.rawurlencode($match[2]);
        }

        return $link->oldSiteUrl();
    }

    /**
     * Папка и имя файла в хранилище UNAS.
     *
     * @return array{folder: string, name: string}
     */
    public static function storageTarget(LegacyLink $link): array
    {
        $path = explode('?', (string) $link->old_url, 2)[0];

        if (preg_match('~^/assets/cache/images/products/[^/]+/(\d+/.+)$~', $path, $match)) {
            $path = '/files/products/images/original/'.$match[1];
        }

        $folder = 'egyeb';
        $rest = ltrim($path, '/');

        foreach (self::FOLDERS as $prefix => $name) {
            if (str_starts_with($path, $prefix)) {
                $folder = $name;
                $rest = substr($path, strlen($prefix));

                break;
            }
        }

        foreach (self::ROOT_PREFIXES as $prefix => $namePrefix) {
            if (str_starts_with($path, $prefix)) {
                $folder = '';
                $rest = $namePrefix.substr($path, strlen($prefix));

                break;
            }
        }

        $extension = pathinfo($rest, PATHINFO_EXTENSION);
        $base = substr($rest, 0, strlen($rest) - ($extension === '' ? 0 : strlen($extension) + 1));
        $base = trim((string) preg_replace(['~[^A-Za-z0-9_-]+~', '~-{2,}~'], ['-', '-'], Str::ascii($base, 'hu')), '-_');
        $extension = strtolower((string) preg_replace('~[^A-Za-z0-9]~', '', $extension));

        return ['folder' => $folder, 'name' => ($base === '' ? 'fajl-'.$link->id : $base).($extension === '' ? '' : '.'.$extension)];
    }

    /**
     * Размер и доступность файлов на старом сайте (HEAD). 404 → «не существует».
     *
     * @param  Builder<LegacyLink>|null  $query
     * @return array{checked: int, found: int, not_found: int, bytes: int}
     */
    public function checkSizes(?Builder $query = null): array
    {
        $stats = ['checked' => 0, 'found' => 0, 'not_found' => 0, 'bytes' => 0];

        ($query ?? self::query())
            ->where('type', LegacyLink::TYPE_FILE)
            ->chunkById(25, function (Collection $links) use (&$stats): void {
                $responses = Http::pool(fn (Pool $pool): array => $links
                    ->map(fn (LegacyLink $link) => $pool->as((string) $link->id)->timeout(30)->connectTimeout(10)->head(self::sourceUrl($link)))
                    ->all());

                foreach ($links as $link) {
                    $response = $responses[(string) $link->id] ?? null;
                    $stats['checked']++;

                    if (! $response instanceof Response) {
                        continue; // сетевая ошибка — не делаем выводов
                    }

                    if ($response->successful()) {
                        $size = (int) $response->header('Content-Length');
                        $stats['found']++;
                        $stats['bytes'] += $size;
                        $link->file_size = $size > 0 ? $size : null;

                        if ($link->file_status === LegacyLink::FILE_NOT_FOUND) {
                            $link->file_status = null;
                            $link->file_error = null;
                        }
                    } elseif (in_array($response->status(), [404, 410], true) && $link->file_status !== LegacyLink::FILE_UPLOADED) {
                        $stats['not_found']++;
                        $link->file_status = LegacyLink::FILE_NOT_FOUND;
                        $link->file_error = 'HTTP '.$response->status().' a régi oldalon';
                    }

                    $link->save();
                }
            });

        return $stats;
    }

    /**
     * Ставит в очередь файлы, которые ещё не в UNAS (кроме несуществующих и слишком больших).
     *
     * @param  Builder<LegacyLink>|null  $query
     * @return array{files: int, bytes: int, jobs: int, too_large: int}
     */
    public function dispatch(?Builder $query = null): array
    {
        $candidates = ($query ?? self::query())
            ->where('type', LegacyLink::TYPE_FILE)
            ->where(fn (Builder $q) => $q->whereNull('file_status')->orWhereIn('file_status', [LegacyLink::FILE_ERROR]))
            ->orderBy('id')
            ->get();

        $tooLarge = $candidates->filter(fn (LegacyLink $link): bool => $link->file_size !== null && $link->file_size > self::maxBytes());
        $links = $candidates->diff($tooLarge);

        if ($links->isEmpty()) {
            return ['files' => 0, 'bytes' => 0, 'jobs' => 0, 'too_large' => $tooLarge->count()];
        }

        // Имена в UNAS: одинаковое имя в одной папке у разных старых URL — добавляем ID ссылки
        $taken = self::query()->whereNotNull('file_storage_path')->whereNotIn('id', $links->modelKeys())->pluck('id', 'file_storage_path')->all();

        foreach ($links as $link) {
            $target = self::storageTarget($link);
            $dir = $target['folder'] === '' ? '' : $target['folder'].'/';
            $path = $dir.$target['name'];

            if (isset($taken[$path]) && $taken[$path] !== $link->id) {
                $path = $dir.pathinfo($target['name'], PATHINFO_FILENAME).'-'.$link->id
                    .(($extension = pathinfo($target['name'], PATHINFO_EXTENSION)) === '' ? '' : '.'.$extension);
            }

            $taken[$path] = $link->id;
            $link->forceFill(['file_storage_path' => $path, 'file_status' => LegacyLink::FILE_QUEUED, 'file_error' => null])->save();
        }

        $chunks = $links->groupBy(fn (LegacyLink $link): string => self::folderOf($link->file_storage_path))
            ->flatMap(fn (Collection $group): array => $this->batches($group->values()));

        foreach ($chunks as $chunk) {
            UploadLegacyFilesToUnas::dispatch($chunk->pluck('id')->all());
        }

        return ['files' => $links->count(), 'bytes' => (int) $links->sum('file_size'), 'jobs' => $chunks->count(), 'too_large' => $tooLarge->count()];
    }

    /**
     * Загружает файлы одной папки и сохраняет их URL в UNAS.
     * UnasRateLimitException пробрасывается — задача повторится.
     *
     * @param  Collection<int, LegacyLink>  $links
     */
    public function upload(Collection $links): void
    {
        foreach ($links->groupBy(fn (LegacyLink $link): string => self::folderOf($link->file_storage_path)) as $folder => $group) {
            $group = $group->values();
            $files = $group->map(fn (LegacyLink $link): array => ['name' => basename($link->file_storage_path), 'url' => self::sourceUrl($link)])->all();

            try {
                $results = $this->client->uploadStorageFiles($folder, $files);
            } catch (UnasRateLimitException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                // Хранилище UNAS заполнено — остальные пачки тоже не пройдут, снимаем их с очереди
                if (str_contains($exception->getMessage(), 'storage limit')) {
                    $this->failQueued('A UNAS tárhely megtelt (a csomag tárhelykorlátja elérve). '.$exception->getMessage());

                    return;
                }

                $results = array_fill(0, count($files), ['status' => 'error', 'error' => $exception->getMessage()]);
            }

            $uploaded = $group->filter(fn (LegacyLink $link, int $index): bool => ($results[$index]['status'] ?? 'error') === 'ok');

            foreach ($group as $index => $link) {
                if (! $uploaded->has($index)) {
                    $this->markError($link, (string) ($results[$index]['error'] ?? 'Nincs válasz a UNAS-tól.'));
                }
            }

            if ($uploaded->isEmpty()) {
                continue;
            }

            // UNAS сохраняет файл как есть: URL = {база хранилища}{папка}/{имя} — getStorage не нужен (лимит 30/час)
            if (($base = $this->storageBaseUrl()) !== null) {
                $uploaded->each(fn (LegacyLink $link) => $link->forceFill([
                    'file_status' => LegacyLink::FILE_UPLOADED,
                    'file_unas_url' => $base.$link->file_storage_path,
                    'file_error' => null,
                ])->save());

                continue;
            }

            try {
                $urls = $this->client->listStorageFiles($folder);
            } catch (UnasRateLimitException $exception) {
                throw $exception; // повтор загрузит файлы заново (перезапись) и получит URL
            } catch (Throwable $exception) {
                $uploaded->each(fn (LegacyLink $link) => $this->markError($link, 'getStorage: '.$exception->getMessage()));

                continue;
            }

            foreach ($uploaded as $link) {
                $url = $urls[basename($link->file_storage_path)] ?? null;

                if ($url === null) {
                    $this->markError($link, 'Feltöltve, de a getStorage nem adta vissza.');

                    continue;
                }

                $link->forceFill(['file_status' => LegacyLink::FILE_UPLOADED, 'file_unas_url' => $url, 'file_error' => null])->save();
                $this->rememberStorageBaseUrl($url, $link->file_storage_path); // следующие пачки обойдутся без getStorage
            }
        }
    }

    /**
     * Пачки для одного setStorage: не больше N файлов и M МБ (UNAS скачивает файлы во время запроса).
     *
     * @param  Collection<int, LegacyLink>  $links
     * @return array<int, Collection<int, LegacyLink>>
     */
    private function batches(Collection $links): array
    {
        $maxFiles = max(1, (int) config('services.unas.legacy_file_batch_size', 50));
        $maxBytes = max(1, (int) config('services.unas.legacy_file_batch_mb', 50)) * 1024 * 1024;
        $batches = [];
        $batch = collect();
        $bytes = 0;

        foreach ($links as $link) {
            $size = (int) $link->file_size;

            if ($batch->isNotEmpty() && ($batch->count() >= $maxFiles || $bytes + $size > $maxBytes)) {
                $batches[] = $batch;
                $batch = collect();
                $bytes = 0;
            }

            $batch->push($link);
            $bytes += $size;
        }

        if ($batch->isNotEmpty()) {
            $batches[] = $batch;
        }

        return $batches;
    }

    /**
     * "https://shop.unas.hu/shop_ordered/{id}/pic/" текущего магазина; null — ещё неизвестно.
     * Берётся из ответа getStorage и хранится по API-ключу: в БД могут быть URL файлов другого (прежнего) магазина.
     */
    private function storageBaseUrl(): ?string
    {
        $this->storageBaseUrl ??= (string) Cache::get(self::storageBaseCacheKey(), '');

        return $this->storageBaseUrl ?: null;
    }

    private function rememberStorageBaseUrl(string $url, string $storagePath): void
    {
        if ($this->storageBaseUrl() === null && str_ends_with($url, '/'.$storagePath)) {
            $this->storageBaseUrl = substr($url, 0, -strlen($storagePath));
            Cache::forever(self::storageBaseCacheKey(), $this->storageBaseUrl);
        }
    }

    public static function storageBaseCacheKey(): string
    {
        return 'unas-storage-base-url:'.md5((string) config('services.unas.api_key'));
    }

    private function failQueued(string $error): void
    {
        self::query()
            ->where('file_status', LegacyLink::FILE_QUEUED)
            ->update(['file_status' => LegacyLink::FILE_ERROR, 'file_error' => mb_substr($error, 0, 2000)]);
    }

    private function markError(LegacyLink $link, string $error): void
    {
        $link->forceFill(['file_status' => LegacyLink::FILE_ERROR, 'file_error' => mb_substr($error, 0, 2000)])->save();
    }
}
