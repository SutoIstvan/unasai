<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Товар старого вебшопа: одна запись = одна версия (ci_product_versions) со своим артикулом.
 *
 * Цена продажи как на старом сайте: action_price, если задана, иначе price × (1 − скидка),
 * где скидка — максимум из скидки производителя и скидок категорий товара.
 */
class LegacyProduct extends Model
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
        'published' => 'boolean',
        'available' => 'boolean',
        'featured' => 'boolean',
        'price_gross' => 'decimal:2',
        'action_price_gross' => 'decimal:2',
        'stock' => 'decimal:2',
        'weight' => 'decimal:3',
        'images' => 'array',
        'params' => 'array',
        'attachments' => 'array',
        'legacy_created_at' => 'datetime',
        'unas_uploaded_at' => 'datetime',
        'unas_relations_at' => 'datetime',
    ];

    public function manufacturer(): BelongsTo
    {
        return $this->belongsTo(LegacyManufacturer::class, 'manufacturer_id');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(LegacyCategory::class, 'legacy_category_product')
            ->withPivot(['is_base', 'sort'])
            ->orderByDesc('legacy_category_product.is_base')
            ->orderBy('legacy_category_product.sort');
    }

    /** Метки → стикеры UNAS. */
    public function stickers(): BelongsToMany
    {
        return $this->belongsToMany(LegacyLabel::class, 'legacy_label_product');
    }

    public function relatedProducts(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'legacy_product_related', 'legacy_product_id', 'related_product_id');
    }

    /**
     * Блок «Csatolmányok» для начала описания: ссылки на прикреплённые документы старого шопа.
     * Ссылки ведут на старый сайт — LegacyLinkRewriter заменяет их на файлы в хранилище UNAS.
     * Документы, на которые описание уже ссылается, не дублируются.
     *
     * @param  array<string, mixed>  $skip  старые пути (/files/products/files/…) => *, которых нет и на старом сайте
     */
    public function attachmentsHtml(array $skip = []): ?string
    {
        $description = rawurldecode(html_entity_decode((string) $this->long_description, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $items = '';

        foreach ($this->attachments ?? [] as $file) {
            $name = trim((string) ($file['name'] ?? ''));
            $path = "/files/products/files/{$this->legacy_id}/{$name}";

            if ($name === '' || isset($skip[$path]) || str_contains($description, $path)) {
                continue;
            }

            $url = 'https://www.florapack.hu/files/products/files/'.$this->legacy_id.'/'.rawurlencode($name);
            $title = trim((string) ($file['title'] ?? '')) ?: $name;
            $items .= '<p><a href="'.e($url).'" target="_blank">'.e($title).'</a></p>';
        }

        return $items === '' ? null : '<p><strong>Csatolmányok</strong></p>'.$items;
    }

    public function baseCategory(): ?LegacyCategory
    {
        return $this->categories->first(fn (LegacyCategory $category): bool => (bool) $category->pivot->is_base)
            ?? $this->categories->first();
    }

    /**
     * Действующая скидка в % и её источник (нужны загруженные manufacturer и categories).
     *
     * @return array{percent: float, source: ?string}
     */
    public function discount(): array
    {
        $best = ['percent' => 0.0, 'source' => null];
        $manufacturerDiscount = (float) ($this->manufacturer?->discount ?? 0);

        if ($manufacturerDiscount > 0) {
            $best = ['percent' => $manufacturerDiscount, 'source' => 'Gyártó: '.$this->manufacturer->name];
        }

        foreach ($this->categories as $category) {
            if ((float) $category->discount > $best['percent']) {
                $best = ['percent' => (float) $category->discount, 'source' => 'Kategória: '.$category->name];
            }
        }

        return $best;
    }

    /** Цена продажи брутто, если она ниже обычной (иначе null). Округляем до целых форинтов. */
    public function salePriceGross(): ?float
    {
        $price = (float) $this->price_gross;

        if ($this->action_price_gross !== null && (float) $this->action_price_gross > 0) {
            $sale = (float) $this->action_price_gross;
        } else {
            $percent = $this->discount()['percent'];
            $sale = $percent > 0 ? $price * (1 - $percent / 100) : null;
        }

        if ($sale === null) {
            return null;
        }

        $sale = round($sale);

        return $sale > 0 && $sale < $price ? $sale : null;
    }
}
