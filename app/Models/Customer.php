<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Покупатель, перенесённый из старого вебшопа (florapack_webshop.ci_users + ci_profiles) для отправки в UNAS.
 */
class Customer extends Model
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
        'newsletter' => 'boolean',
        'reward' => 'integer',
        'discount' => 'decimal:2',
        'registered_at' => 'datetime',
        'last_login_at' => 'datetime',
        'unas_uploaded_at' => 'datetime',
    ];
}
