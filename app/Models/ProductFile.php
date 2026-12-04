<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductFile extends Model
{
    public const STATUS_NEW = 'new';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_UPLOADED = 'uploaded';

    public const STATUS_ERROR = 'error';

    protected $fillable = [
        'legacy_id',
        'csv_product_id',
        'filename',
        'title',
        'source_url',
        'unas_url',
        'upload_status',
        'error',
        'uploaded_at',
    ];

    protected $casts = [
        'uploaded_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'csv_product_id', 'csv_id');
    }

    /** Ссылка, которая попадает в описание товара: UNAS, если файл уже загружен, иначе исходная. */
    public function publicUrl(): string
    {
        return $this->unas_url ?: $this->source_url;
    }
}
