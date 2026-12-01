<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Historial de precios de producto. Lo escribe ProductObserver (y el backfill);
 * no se edita ni se borra desde la API.
 */
class ProductPrice extends Model
{
    protected $table = 'product_prices';

    protected $fillable = [
        'id_product', 'price_purchase', 'percentage_min', 'percentage_may', 'price_min', 'price_unit',
        'valid_from', 'source', 'is_approximate', 'id_user', 'id_stock_detail',
    ];

    protected $casts = [
        'is_approximate' => 'boolean',
        'valid_from' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class, 'id_product');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'id_user');
    }
}
