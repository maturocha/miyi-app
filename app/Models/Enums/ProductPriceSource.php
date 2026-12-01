<?php

namespace App\Models\Enums;

/**
 * Origen de una fila de product_prices.
 */
class ProductPriceSource
{
    /** Ingreso de stock con update_base_price = true y costo > 0. */
    const STOCK_IN = 'stock_in';
    /** Alta o edición del producto (ABM). */
    const MANUAL_EDIT = 'manual_edit';
    /** Migración 2026_12_01_100003 (historial reconstruido). */
    const BACKFILL = 'backfill';

    public static function all(): array
    {
        return [
            self::STOCK_IN,
            self::MANUAL_EDIT,
            self::BACKFILL,
        ];
    }
}
