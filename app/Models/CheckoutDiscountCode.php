<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CheckoutDiscountCode extends Model
{
    protected $fillable = ['code', 'amount_minor', 'service_ids', 'active', 'banner_text', 'subtotal_over_minor', 'first_order_only'];

    protected $casts = [
        'amount_minor' => 'integer',
        'service_ids' => 'array',
        'active' => 'boolean',
        'subtotal_over_minor' => 'integer',
        'first_order_only' => 'boolean',
    ];
}
