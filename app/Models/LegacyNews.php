<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Новость старого сайта (ci_news, /hir/{id}/{slug}). В UNAS: запись блога (unas_content_id) на странице «Hírek». */
class LegacyNews extends Model
{
    public const UNAS_QUEUED = 'queued';

    public const UNAS_UPLOADED = 'uploaded';

    public const UNAS_ERROR = 'error';

    public const UNAS_STATUS_LABELS = [
        self::UNAS_QUEUED => 'Sorban áll',
        self::UNAS_UPLOADED => 'Feltöltve',
        self::UNAS_ERROR => 'Hiba',
    ];

    protected $table = 'legacy_news';

    protected $guarded = ['id'];

    protected $casts = [
        'published' => 'boolean',
        'published_at' => 'datetime',
        'legacy_updated_at' => 'datetime',
        'unas_uploaded_at' => 'datetime',
    ];

    /** Адрес новости на старом сайте. */
    public function oldUrl(): string
    {
        return "/hir/{$this->legacy_id}/{$this->sef_url}";
    }
}
