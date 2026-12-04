<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Категория старого вебшопа (ci_categories, nested set → parent_id). discount — % скидки на товары категории. */
class LegacyCategory extends Model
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
        'discount' => 'decimal:2',
        'unas_uploaded_at' => 'datetime',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(LegacyProduct::class, 'legacy_category_product')
            ->withPivot(['is_base', 'sort']);
    }

    /** Путь вида "Kerti tó › Szivattyúk". */
    public function path(): string
    {
        $names = [];

        for ($category = $this; $category !== null; $category = $category->parent) {
            if ($category->depth > 0) {
                array_unshift($names, $category->name);
            }
        }

        return implode(' › ', $names);
    }
}
