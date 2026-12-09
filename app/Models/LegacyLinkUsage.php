<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Где встречается ссылка: описание товара или категории. */
class LegacyLinkUsage extends Model
{
    public const SOURCE_PRODUCT = 'product';

    public const SOURCE_CATEGORY = 'category';

    public const SOURCE_PAGE = 'page';

    public const SOURCE_NEWS = 'news';

    public const SOURCE_GALLERY = 'gallery';

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $guarded = [];

    public function link(): BelongsTo
    {
        return $this->belongsTo(LegacyLink::class, 'legacy_link_id');
    }

    /** "SKU — название" или "Kategória: путь". */
    public function sourceLabel(): string
    {
        if ($this->source_type === self::SOURCE_CATEGORY) {
            $category = LegacyCategory::query()->find($this->source_id);

            return 'Kategória: '.($category?->name ?? "#{$this->source_id}");
        }

        if ($this->source_type === self::SOURCE_PAGE) {
            return 'Oldal: '.(LegacyPage::query()->whereKey($this->source_id)->value('title') ?? "#{$this->source_id}");
        }

        if ($this->source_type === self::SOURCE_NEWS) {
            return 'Hír: '.(LegacyNews::query()->whereKey($this->source_id)->value('title') ?? "#{$this->source_id}");
        }

        if ($this->source_type === self::SOURCE_GALLERY) {
            return 'Galéria: '.(LegacyGallery::query()->whereKey($this->source_id)->value('title') ?? "#{$this->source_id}");
        }

        $product = LegacyProduct::query()->find($this->source_id, ['sku', 'name']);

        return $product ? "{$product->sku} — {$product->name}" : "Termék #{$this->source_id}";
    }
}
