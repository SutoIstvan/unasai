<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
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

    /**
     * ci_users.group_id администраторов старого шопа (8 учётных записей). По ТЗ они не переносятся как покупатели:
     * администраторов UNAS заводят вручную.
     */
    public const ADMIN_GROUP_ID = 1;

    protected $guarded = ['id'];

    /**
     * Без администраторов старого шопа: Customer::query()->migratable().
     *
     * @param  Builder<Customer>  $query
     */
    public function scopeMigratable(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('legacy_group_id')->orWhere('legacy_group_id', '!=', self::ADMIN_GROUP_ID));
    }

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
