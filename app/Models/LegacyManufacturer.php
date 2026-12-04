<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Производитель старого вебшопа (ci_manufacturers). discount — % скидки на все его товары. */
class LegacyManufacturer extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'active' => 'boolean',
        'discount' => 'decimal:2',
    ];

    public function products(): HasMany
    {
        return $this->hasMany(LegacyProduct::class, 'manufacturer_id');
    }
}
