<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Stock;
use App\Models\Stock_details;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Carga de un movimiento de stock (POST /stock): cabecera + líneas en una sola
 * transacción, y la decisión de mover o no el precio base en cada línea de ingreso.
 *
 * Es el único lugar del código que inserta en stock_details.
 *
 * NO suma products.stock: lo hace el trigger de DB tr_update_stock al insertar
 * cada línea (sigue vivo). Sumarlo acá lo duplicaría.
 */
class StockEntryService
{
    /** @var ProductPriceService */
    private $prices;

    public function __construct(ProductPriceService $prices)
    {
        $this->prices = $prices;
    }

    /**
     * @param array $data validado por StockFormRequest: type, notes, items[]
     *   (id_product, quantity y, si type=in, id_provider, price_purchase y
     *   update_base_price opcional, default true)
     */
    public function register(array $data, ?int $userId): Stock
    {
        return DB::transaction(function () use ($data, $userId) {
            $type = $data['type'];
            $stock = Stock::create([
                'id_user' => $userId,
                'date' => Carbon::now()->timezone('America/Argentina/Buenos_Aires'),
                'type' => $type,
                'notes' => $data['notes'] ?? '',
            ]);

            foreach ($data['items'] ?? [] as $item) {
                $this->registerLine($stock, $type, $item, $userId);
            }

            return $stock;
        });
    }

    private function registerLine(Stock $stock, string $type, array $item, ?int $userId): void
    {
        $isIn = $type === 'in';
        $values = [
            'id_stock' => $stock->id,
            'id_product' => $item['id_product'],
            'quantity' => $isIn ? $item['quantity'] : -abs($item['quantity']),
        ];

        $movesBasePrice = false;
        if ($isIn) {
            $values['id_provider'] = $item['id_provider'];
            $values['price_purchase'] = $item['price_purchase'];
            $movesBasePrice = $this->wantsBasePriceUpdate($item) && (float) $item['price_purchase'] > 0;
        }
        // Lo que efectivamente pasó: true solo si esta línea movió el precio base.
        $values['update_base_price'] = $movesBasePrice;

        $detail = Stock_details::create($values);

        if ($movesBasePrice) {
            // Se lee después de insertar la línea (el trigger de cantidad ya corrió);
            // save() solo escribe columnas de precio, nunca stock.
            $product = Product::withTrashed()->lockForUpdate()->findOrFail($item['id_product']);
            $this->prices->applyPurchaseCost($product, $detail, $userId);
        }
    }

    /**
     * Sin el campo (o null) se comporta como antes: actualiza el precio base.
     */
    private function wantsBasePriceUpdate(array $item): bool
    {
        if (!array_key_exists('update_base_price', $item) || $item['update_base_price'] === null) {
            return true;
        }

        return filter_var($item['update_base_price'], FILTER_VALIDATE_BOOLEAN);
    }
}
