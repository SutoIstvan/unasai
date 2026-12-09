<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Ссылка на старый сайт из описаний. Куда она ведёт в UNAS (по приоритету):
 *  1. target_url — задан вручную;
 *  2. unlink — ссылку убрать, текст оставить;
 *  3. автоматически: товар/категория, уже загруженные в UNAS → "/{sef_url}";
 *  4. иначе ссылка остаётся на старый сайт (пока он работает).
 */
class LegacyLink extends Model
{
    public const TYPE_PRODUCT = 'product';

    public const TYPE_CATEGORY = 'category';

    public const TYPE_PAGE = 'page';

    public const TYPE_NEWS = 'news';

    public const TYPE_BLOG = 'blog';

    public const TYPE_GALLERY = 'gallery';

    public const TYPE_FILE = 'file';

    public const TYPE_OTHER = 'other';

    public const TYPE_LABELS = [
        self::TYPE_PRODUCT => 'Termék',
        self::TYPE_CATEGORY => 'Kategória',
        self::TYPE_PAGE => 'Oldal',
        self::TYPE_NEWS => 'Hír',
        self::TYPE_BLOG => 'Blog',
        self::TYPE_GALLERY => 'Galéria',
        self::TYPE_FILE => 'Fájl / kép',
        self::TYPE_OTHER => 'Egyéb',
    ];

    public const STATUS_AUTO = 'auto';

    public const STATUS_MANUAL = 'manual';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_UNLINK = 'unlink';

    public const STATUS_MISSING = 'missing';

    public const STATUS_LABELS = [
        self::STATUS_AUTO => 'Automatikus',
        self::STATUS_MANUAL => 'Kézi cél',
        self::STATUS_WAITING => 'Cél még nincs a UNAS-ban',
        self::STATUS_UNLINK => 'Link eltávolítva',
        self::STATUS_MISSING => 'Nincs cél',
    ];

    public const STATUS_COLORS = [
        self::STATUS_AUTO => 'success',
        self::STATUS_MANUAL => 'info',
        self::STATUS_WAITING => 'warning',
        self::STATUS_UNLINK => 'gray',
        self::STATUS_MISSING => 'danger',
    ];

    /** Перенос файла в хранилище UNAS (только для type=file). */
    public const FILE_QUEUED = 'queued';

    public const FILE_UPLOADED = 'uploaded';

    public const FILE_ERROR = 'error';

    public const FILE_NOT_FOUND = 'not_found';

    public const FILE_STATUS_LABELS = [
        self::FILE_QUEUED => 'Sorban áll',
        self::FILE_UPLOADED => 'Feltöltve',
        self::FILE_ERROR => 'Hiba',
        self::FILE_NOT_FOUND => 'Nem létezik (404)',
    ];

    public const FILE_STATUS_COLORS = [
        self::FILE_QUEUED => 'warning',
        self::FILE_UPLOADED => 'success',
        self::FILE_ERROR => 'danger',
        self::FILE_NOT_FOUND => 'danger',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'unlink' => 'boolean',
        'file_size' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (LegacyLink $link): void {
            $link->target_url = self::cleanTargetUrl($link->target_url);
            $link->status = $link->computeStatus();
        });
    }

    public static function hashFor(string $oldUrl): string
    {
        return sha1($oldUrl);
    }

    /** Новый адрес с домена florapack.hu/UNAS делаем относительным — работает и до, и после смены DNS. */
    public static function cleanTargetUrl(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '') {
            return null;
        }

        if (preg_match('~^https?://(?:www\.)?(?:florapack\.hu|[a-z0-9-]+\.unas\.hu)(/.*)?$~i', $url, $match)) {
            return ($match[1] ?? '') === '' ? '/' : $match[1];
        }

        return $url;
    }

    public function target(): MorphTo
    {
        return $this->morphTo();
    }

    public function usages(): HasMany
    {
        return $this->hasMany(LegacyLinkUsage::class);
    }

    /** Найденный товар/категория уже есть в UNAS → его адрес; файл загружен в хранилище UNAS → его URL. */
    public function autoUrl(): ?string
    {
        if ($this->type === self::TYPE_FILE) {
            return $this->file_unas_url;
        }

        $target = $this->target;

        if (($target instanceof LegacyProduct || $target instanceof LegacyCategory) && $target->unas_id !== null && $target->sef_url) {
            return '/'.$target->sef_url;
        }

        if ($target instanceof LegacyPage && $target->unas_page_id !== null && $target->sef_url) {
            return '/'.$target->sef_url;
        }

        if ($target instanceof LegacyNews && $target->unas_content_id !== null && $target->sef_url) {
            return '/'.$target->sef_url;
        }

        if ($target instanceof LegacyGallery && $target->unas_page_id !== null && $target->sef_url) {
            return '/'.$target->sef_url;
        }

        // Список новостей → страница-блог «Hírek» в UNAS
        if ($this->type === self::TYPE_NEWS && in_array($this->old_url, ['/hirek', '/hir'], true)) {
            return self::newsPageUrl();
        }

        // Список галерей → страница «Képgaléria» (создаётся при загрузке первой галереи)
        if ($this->type === self::TYPE_GALLERY && $this->old_url === '/kepgaleria') {
            return self::galleryPageUrl();
        }

        return null;
    }

    public static function galleryPageUrl(): string
    {
        return '/'.trim((string) config('services.unas.gallery_page_sef', 'kepgaleria'), '/');
    }

    public static function newsPageUrl(): string
    {
        return '/'.trim((string) config('services.unas.news_page_sef', 'hirek'), '/');
    }

    /** Адрес для подстановки в описание; null — не менять (или убрать ссылку, если unlink). */
    public function effectiveUrl(): ?string
    {
        if ($this->target_url !== null) {
            return $this->target_url;
        }

        return $this->unlink ? null : $this->autoUrl();
    }

    public function shouldUnlink(): bool
    {
        return $this->target_url === null && $this->unlink;
    }

    public function computeStatus(): string
    {
        return match (true) {
            $this->target_url !== null => self::STATUS_MANUAL,
            $this->unlink => self::STATUS_UNLINK,
            $this->autoUrl() !== null => self::STATUS_AUTO,
            $this->target_id !== null => self::STATUS_WAITING,
            $this->type === self::TYPE_FILE && $this->file_status !== self::FILE_NOT_FOUND => self::STATUS_WAITING,
            default => self::STATUS_MISSING,
        };
    }

    public function fileSizeLabel(): ?string
    {
        return $this->file_size === null ? null : number_format($this->file_size / 1048576, 1, ',', ' ').' MB';
    }

    /** Ссылка на старом сайте (для проверки в браузере). */
    public function oldSiteUrl(): string
    {
        [$path, $query] = array_pad(explode('?', (string) $this->old_url, 2), 2, null);

        return 'https://www.florapack.hu'.implode('/', array_map('rawurlencode', explode('/', $path))).($query !== null ? '?'.$query : '');
    }
}
