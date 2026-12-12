<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Заказ старого вебшопа (florapack_webshop.ci_orders) для переноса истории в UNAS.
 *
 * items: [{sku: ?string, name, qty, price_gross, type: product|discount}]
 * customer_data: снимок ci_orders.user_datas (адреса на момент заказа)
 */
class Order extends Model
{
    public const UNAS_QUEUED = 'queued';

    public const UNAS_UPLOADED = 'uploaded';

    public const UNAS_ERROR = 'error';

    public const UNAS_STATUS_LABELS = [
        self::UNAS_QUEUED => 'Sorban áll',
        self::UNAS_UPLOADED => 'Feltöltve',
        self::UNAS_ERROR => 'Hiba',
    ];

    /** Статус старого шопа → подпись. «unfinished» — неоформленные (closed=0), по умолчанию не переносим. */
    public const LEGACY_STATUS_LABELS = [
        'product_is_complete' => 'Teljesítve',
        'completed' => 'Lezárva',
        'all' => 'Lezárva (all)',
        'in_progress' => 'Folyamatban',
        'unprocessed' => 'Feldolgozatlan',
        'unfinished' => 'Befejezetlen (nem véglegesített)',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'items' => 'array',
        'customer_data' => 'array',
        'ordered_at' => 'datetime',
        'unas_uploaded_at' => 'datetime',
        'total_gross' => 'decimal:2',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'legacy_user_id', 'legacy_id');
    }

    /**
     * Заказы, которые ждут отправки в UNAS: не отправленные (или с ошибкой) и не неоформленные.
     *
     * @return Builder<Order>
     */
    public static function pendingUpload(): Builder
    {
        return self::query()
            ->whereNull('unas_key')
            ->where('legacy_status', '!=', 'unfinished')
            ->where(fn (Builder $q) => $q->whereNull('unas_status')->orWhere('unas_status', self::UNAS_ERROR));
    }
}
