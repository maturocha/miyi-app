<?php

namespace App\Services;

use App\Models\Enums\ProductPriceSource;
use App\Models\Product;
use App\Models\Stock_details;

/**
 * Servicio de escritura de productos. Centraliza cómo se guarda un producto
 * (saveProduct) y sus precios: el cálculo de los precios de venta
 * (price_unit mayorista, price_min minorista) a partir del costo base
 * (products.price_purchase) y el cambio de costo por ingreso de stock
 * (applyPurchaseCost). Es una de sus responsabilidades, no la única.
 *
 * El historial (product_prices) lo escribe ProductObserver al guardar; este
 * servicio le pasa el contexto (origen, usuario, línea de stock) en
 * Product::$priceChangeContext.
 */
class ProductService
{
    /**
     * Precios de venta = costo + costo * % / 100, redondeados a 2 decimales
     * (number_format, half-up), igual que lo hacía ProductFormRequest. Los
     * porcentajes se usan tal cual (el trigger viejo los leía en FLOAT(4,2) y
     * recortaba 100 a 99.99).
     *
     * @param mixed $pricePurchase
     * @param mixed $percentageMay
     * @param mixed $percentageMin
     * @return array{price_unit: string, price_min: string}
     */
    public static function salePrices($pricePurchase, $percentageMay, $percentageMin): array
    {
        $cost = (float) $pricePurchase;

        return [
            'price_unit' => number_format($cost + (($cost * (float) $percentageMay) / 100), 2, '.', ''),
            'price_min' => number_format($cost + (($cost * (float) $percentageMin) / 100), 2, '.', ''),
        ];
    }

    /**
     * Alta/edición desde el ABM. Los precios de venta no se editan a mano: se
     * recalculan desde costo y porcentajes (se ignoran price_unit/price_min de $data).
     */
    public function saveProduct(Product $product, array $data, ?int $userId): Product
    {
        $product->fill($data);
        $product->fill(self::salePrices($product->price_purchase, $product->percentage_may, $product->percentage_min));

        $this->saveWithContext($product, [
            'source' => ProductPriceSource::MANUAL_EDIT,
            'id_user' => $userId,
            'id_stock_detail' => null,
        ]);

        return $product;
    }

    /**
     * Ingreso de stock que mueve el precio base: el costo de la línea pasa a ser
     * el costo base y se recalculan los precios de venta con los porcentajes
     * actuales del producto. Con costo <= 0 no hace nada (como el trigger).
     * No toca products.stock (lo suma Stock_details al crear la línea).
     *
     * @return bool si actualizó el producto
     */
    public function applyPurchaseCost(Product $product, Stock_details $detail, ?int $userId): bool
    {
        $cost = (float) $detail->price_purchase;
        if ($cost <= 0) {
            return false;
        }

        $product->price_purchase = $detail->price_purchase;
        $product->fill(self::salePrices($cost, $product->percentage_may, $product->percentage_min));

        $this->saveWithContext($product, [
            'source' => ProductPriceSource::STOCK_IN,
            'id_user' => $userId,
            'id_stock_detail' => (int) $detail->id,
        ]);

        return true;
    }

    private function saveWithContext(Product $product, array $context): void
    {
        $product->priceChangeContext = $context;
        try {
            $product->save();
        } finally {
            $product->priceChangeContext = null;
        }
    }
}
