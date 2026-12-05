<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Тартальми страница старого сайта (ci_pages, /oldal/{slug}). В UNAS: пункт меню (unas_page_id) + блок текста (unas_content_id). */
class LegacyPage extends Model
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
        'menu' => 'boolean',
        'footer_menu' => 'boolean',
        'contact_form' => 'boolean',
        'front_page' => 'boolean',
        'legacy_updated_at' => 'datetime',
        'unas_uploaded_at' => 'datetime',
    ];

    /** Имя пункта меню в UNAS. */
    public function menuName(): string
    {
        return $this->menu_title ?: $this->title;
    }

    /** Главная страница старого сайта в UNAS не переносится — там своя главная. */
    public function isUploadable(): bool
    {
        return ! $this->front_page;
    }
}
