<?php

namespace App\Observers;

use App\Models\Enums\ProductPriceSource;
use App\Models\Product;
use App\Models\ProductPrice;
use Illuminate\Support\Facades\Auth;

/**
 * Escribe una fila en product_prices cada vez que se crea un producto o cambian
 * su costo base, sus porcentajes o sus precios de venta.
 *
 * El origen viene de Product::$priceChangeContext (lo setea ProductPriceService);
 * sin contexto se asume manual_edit con el usuario autenticado.
 */
class ProductObserver
{
    const PRICE_FIELDS = ['price_purchase', 'percentage_min', 'percentage_may', 'price_min', 'price_unit'];

    public function created(Product $product)
    {
        $this->record($product);
    }

    public function updated(Product $product)
    {
        if ($this->pricesChanged($product)) {
            $this->record($product);
        }
    }

    /**
     * En `updated` el original todavía no se sincronizó, así que isDirty() refleja
     * lo que se acaba de guardar. Se compara además por valor numérico: Eloquent
     * marca dirty "1000" vs "1000.00" (compara strings), y eso no es un cambio.
     */
    private function pricesChanged(Product $product): bool
    {
        foreach (self::PRICE_FIELDS as $field) {
            if (!$product->isDirty($field)) {
                continue;
            }
            if (abs((float) $product->getAttribute($field) - (float) $product->getOriginal($field)) >= 0.005) {
                return true;
            }
        }

        return false;
    }

    private function record(Product $product): void
    {
        $context = $product->priceChangeContext ?: [
            'source' => ProductPriceSource::MANUAL_EDIT,
            'id_user' => Auth::id(),
            'id_stock_detail' => null,
        ];

        ProductPrice::create([
            'id_product' => $product->id,
            'price_purchase' => (float) $product->price_purchase,
            'percentage_min' => (float) $product->percentage_min,
            'percentage_may' => (float) $product->percentage_may,
            'price_min' => (float) $product->price_min,
            'price_unit' => (float) $product->price_unit,
            'valid_from' => now(),
            'source' => $context['source'],
            'is_approximate' => false,
            'id_user' => $context['id_user'] ?? null,
            'id_stock_detail' => $context['id_stock_detail'] ?? null,
        ]);
    }
}
