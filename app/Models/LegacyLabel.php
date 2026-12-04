<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Метка товара старого шопа (ci_labels) → стикер (matrica) UNAS. */
class LegacyLabel extends Model
{
    public const UNAS_QUEUED = 'queued';

    public const UNAS_UPLOADED = 'uploaded';

    public const UNAS_ERROR = 'error';

    public const UNAS_STATUS_LABELS = [
        self::UNAS_QUEUED => 'Sorban áll',
        self::UNAS_UPLOADED => 'Feltöltve',
        self::UNAS_ERROR => 'Hiba',
    ];

    /** Позиции стикера в UNAS. */
    public const POSITIONS = [
        'on_top_left' => 'Képen bal felül',
        'on_top_right' => 'Képen jobb felül',
        'on_bottom_left' => 'Képen bal alul',
        'on_bottom_right' => 'Képen jobb alul',
        'above' => 'Kép felett',
        'under' => 'Kép alatt',
    ];

    public const SIZES = [
        'very_small' => 'Nagyon kicsi',
        'small' => 'Kicsi',
        'medium' => 'Közepes',
        'large' => 'Nagy',
        'very_large' => 'Nagyon nagy',
    ];

    /** Цвет фона по умолчанию (по началу имени метки). */
    private const BACKGROUNDS = [
        'Akci' => '#E30613',
        'Új' => '#2E7D32',
        '2026 Új' => '#2E7D32',
        'Ajánljuk' => '#F57C00',
        'Megbízható' => '#1565C0',
        'Jó ár' => '#6A1B9A',
        'Eco' => '#558B2F',
        'Természetes' => '#558B2F',
        'Úszótó' => '#00838F',
        'Népszerű' => '#C2185B',
        'Ajándék' => '#AD1457',
    ];

    public static function defaultBackground(string $name): string
    {
        foreach (self::BACKGROUNDS as $prefix => $color) {
            if (str_starts_with($name, $prefix)) {
                return $color;
            }
        }

        return '#333333';
    }

    /**
     * Наше правило (не условие UNAS): в UNAS стикер ручной, а к товару его ставим при отправке,
     * если у товара есть настоящая акционная цена (action_price), без постоянных скидок производителя.
     */
    public const LEGACY_ACTION = 'legacy_action';

    /** Условие показа стикера в UNAS (AutoDisplayCondition). */
    public const AUTO_CONDITIONS = [
        'manual' => 'Kézi (a termékhez rendelt)',
        self::LEGACY_ACTION => 'Akciós árú termékek (régi webshop akciói)',
        'sale' => 'Automatikus: akciós termékek',
        'new' => 'Automatikus: új termékek',
        'on_stock' => 'Automatikus: raktáron',
        'to_order' => 'Automatikus: rendelhető',
        'no_stock' => 'Automatikus: nincs raktáron',
    ];

    /**
     * Метки, которые при первом импорте сразу получают условие: имя => условие.
     * «Új» — условие UNAS new: показывается на товарах со статусом «Aktív, Új» (см. marksNew()).
     */
    public const DEFAULT_AUTO = [
        'Akciós' => self::LEGACY_ACTION,
        'Új' => 'new',
    ];

    /**
     * API UNAS не даёт привязать стикер к товару (setProduct Stickers → "No modifiable data", проверено),
     * поэтому «новинки» отмечаем статусом товара «Aktív, Új» (2), а стикер «Új» UNAS ставит сам.
     * Сюда относятся все метки «Új», «Új 2025», «2026 Új» и т.п.
     */
    public function marksNew(): bool
    {
        return (bool) preg_match('/(^|\s)Új(\s|$)/u', $this->name);
    }

    /** Позиция в старом шопе (1–4) → позиция UNAS (углы картинки). */
    public const LEGACY_POSITION_MAP = [
        1 => 'on_top_left',
        2 => 'on_top_right',
        3 => 'on_bottom_left',
        4 => 'on_bottom_right',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'enabled' => 'boolean',
        'visible_on_list' => 'boolean',
        'visible_on_details' => 'boolean',
        'unas_uploaded_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Настройки загруженного стикера изменили во вкладке — его нужно отправить заново
        static::saving(function (LegacyLabel $label): void {
            if ($label->unas_status === self::UNAS_UPLOADED
                && $label->isDirty(['name', 'position', 'sticker_size', 'background_color', 'font_color', 'visible_on_list', 'visible_on_details', 'auto_condition'])) {
                $label->unas_status = null;
            }
        });
    }

    /** Стикер показывается по условию UNAS (sale, new…), а не по привязке к товарам. */
    public function isAutomatic(): bool
    {
        return ! in_array($this->auto_condition, ['manual', self::LEGACY_ACTION], true);
    }

    /** Условие, которое уходит в UNAS: наши правила там — обычные ручные стикеры. */
    public function unasCondition(): string
    {
        return $this->isAutomatic() ? $this->auto_condition : 'manual';
    }

    /** Должен ли стикер стоять на товаре (ручная привязка или правило «akciós ár»). */
    public function appliesTo(LegacyProduct $product): bool
    {
        if ($this->auto_condition === self::LEGACY_ACTION) {
            return (float) $product->action_price_gross > 0 && $product->salePriceGross() !== null;
        }

        return ! $this->isAutomatic() && $product->stickers->contains($this);
    }

    /**
     * Товары, на которых стикер должен стоять (для ручного назначения в админке UNAS):
     * привязанные метки или правило «akciós ár».
     *
     * @return Builder<LegacyProduct>
     */
    public function targetProducts(): Builder
    {
        if ($this->auto_condition === self::LEGACY_ACTION) {
            return LegacyProduct::query()
                ->where('action_price_gross', '>', 0)
                ->whereColumn('action_price_gross', '<', 'price_gross');
        }

        return LegacyProduct::query()->whereHas('stickers', fn (Builder $q) => $q->whereKey($this->id));
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(LegacyProduct::class, 'legacy_label_product');
    }
}
