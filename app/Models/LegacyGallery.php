<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Галерея старого сайта (ci_galleries, /kepgaleria/{id}/{slug}).
 * В UNAS: страница (unas_page_id) под «Képgaléria» с блоком описания (unas_content_id) и блоком картинок (unas_gallery_content_id).
 */
class LegacyGallery extends Model
{
    public const UNAS_QUEUED = 'queued';

    public const UNAS_UPLOADED = 'uploaded';

    public const UNAS_ERROR = 'error';

    public const UNAS_STATUS_LABELS = [
        self::UNAS_QUEUED => 'Sorban áll',
        self::UNAS_UPLOADED => 'Feltöltve',
        self::UNAS_ERROR => 'Hiba',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'active' => 'boolean',
        'images' => 'array',
        'unas_uploaded_at' => 'datetime',
    ];

    /** Адрес галереи на старом сайте. */
    public function oldUrl(): string
    {
        return "/kepgaleria/{$this->legacy_id}/{$this->sef_url}";
    }

    /** Картинки как HTML — для сканера ссылок (файлы попадают в legacy_links и загружаются в хранилище UNAS). */
    public function imagesHtml(): string
    {
        return collect($this->images ?? [])
            ->map(fn (array $image): string => '<img src="'.e(self::encodePath($image['path'])).'">')
            ->implode('');
    }

    /** "/files/a b.jpg" → "/files/a%20b.jpg" (сканер ссылок удаляет пробелы из URL). */
    public static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
