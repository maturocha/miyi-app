<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fila del historial de precios (product_prices).
 *
 * `date` y `price` son los nombres que tenía history_prices antes (fecha del
 * ingreso y costo); se mantienen como alias de valid_from y price_purchase para
 * no romper al front actual.
 */
class ProductPriceResource extends JsonResource
{
    public function toArray($request)
    {
        $validFrom = $this->valid_from ? $this->valid_from->toDateTimeString() : null;

        return [
            'id' => (int) $this->id,
            'price_purchase' => (float) $this->price_purchase,
            'percentage_min' => (float) $this->percentage_min,
            'percentage_may' => (float) $this->percentage_may,
            'price_min' => (float) $this->price_min,
            'price_unit' => (float) $this->price_unit,
            'valid_from' => $validFrom,
            'source' => $this->source,
            'is_approximate' => (bool) $this->is_approximate,
            'user' => $this->user ? ['id' => (int) $this->user->id, 'name' => $this->user->name] : null,
            'id_stock_detail' => $this->id_stock_detail !== null ? (int) $this->id_stock_detail : null,
            // Compatibilidad con el formato anterior ({date, price}).
            'date' => $validFrom,
            'price' => (float) $this->price_purchase,
        ];
    }
}
