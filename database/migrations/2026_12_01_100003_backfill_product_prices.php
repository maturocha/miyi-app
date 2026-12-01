<?php

use App\Models\Enums\ProductPriceSource;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Stock_details;
use App\Services\ProductPriceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;

/**
 * Backfill de product_prices desde lo que ya hay en la base.
 *
 * 1. Una fila por cada línea de stock con costo > 0, en orden de fecha
 *    (stocks.created_at, la misma que usaba history_prices), source=backfill,
 *    is_approximate=true: el costo es el real de la compra, pero los precios de
 *    venta se calculan con los porcentajes ACTUALES del producto (los de ese
 *    momento no se guardaron).
 * 2. Una fila por producto con su estado actual (costo, porcentajes y precios
 *    tal cual están en products), para cubrir ediciones manuales que no pasaron
 *    por stock. valid_from = la fecha más reciente entre products.updated_at y
 *    el último ingreso del producto; is_approximate=false (los valores son exactos).
 *
 * Escribe directo a la tabla con insert() masivo: no dispara observers ni toca
 * products ni stock_details.
 *
 * Idempotente: salta las líneas de stock que ya tienen fila (id_stock_detail) y
 * los productos que ya tienen su fila de estado actual (backfill sin
 * id_stock_detail). Correrla dos veces no duplica.
 *
 * Revertir: down() borra las filas source=backfill (o vaciar product_prices).
 */
class BackfillProductPrices extends Migration
{
    private const CHUNK = 1000;

    public function up()
    {
        Model::withoutEvents(function () {
            $products = Product::withTrashed()
                ->get(['id', 'price_purchase', 'percentage_may', 'percentage_min', 'price_min', 'price_unit', 'created_at', 'updated_at'])
                ->keyBy('id');

            $stockRows = $this->backfillStockEntries($products);
            $currentRows = $this->backfillCurrentState($products);

            if (!app()->runningUnitTests()) {
                echo "Backfill product_prices: $stockRows fila(s) de ingresos, $currentRows fila(s) de estado actual.\n";
            }
        });
    }

    public function down()
    {
        ProductPrice::where('source', ProductPriceSource::BACKFILL)->delete();
    }

    private function backfillStockEntries($products): int
    {
        $done = array_flip(ProductPrice::whereNotNull('id_stock_detail')->pluck('id_stock_detail')->all());
        $inserted = 0;

        Stock_details::query()
            ->join('stocks', 'stock_details.id_stock', '=', 'stocks.id')
            ->where('stock_details.price_purchase', '>', 0)
            ->orderBy('stocks.created_at')
            ->orderBy('stock_details.id')
            ->select('stock_details.id', 'stock_details.id_product', 'stock_details.price_purchase',
                'stocks.created_at as stock_created_at', 'stocks.date as stock_date', 'stocks.id_user as stock_user')
            ->chunk(self::CHUNK, function ($details) use ($products, &$done, &$inserted) {
                $rows = [];
                $now = now();
                foreach ($details as $detail) {
                    $product = $products->get($detail->id_product);
                    if (!$product || isset($done[$detail->id])) {
                        continue;
                    }
                    $prices = ProductPriceService::salePrices($detail->price_purchase, $product->percentage_may, $product->percentage_min);
                    $rows[] = [
                        'id_product' => $product->id,
                        'price_purchase' => (float) $detail->price_purchase,
                        'percentage_min' => (float) $product->percentage_min,
                        'percentage_may' => (float) $product->percentage_may,
                        'price_min' => $prices['price_min'],
                        'price_unit' => $prices['price_unit'],
                        'valid_from' => $detail->stock_created_at ?: $detail->stock_date,
                        'source' => ProductPriceSource::BACKFILL,
                        'is_approximate' => true,
                        'id_user' => $detail->stock_user,
                        'id_stock_detail' => $detail->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $done[$detail->id] = true;
                }
                if ($rows) {
                    ProductPrice::insert($rows);
                    $inserted += count($rows);
                }
            });

        return $inserted;
    }

    private function backfillCurrentState($products): int
    {
        $alreadyDone = array_flip(ProductPrice::where('source', ProductPriceSource::BACKFILL)
            ->whereNull('id_stock_detail')
            ->pluck('id_product')
            ->all());

        $lastEntry = ProductPrice::where('source', ProductPriceSource::BACKFILL)
            ->whereNotNull('id_stock_detail')
            ->groupBy('id_product')
            ->selectRaw('id_product, MAX(valid_from) as last_valid_from')
            ->pluck('last_valid_from', 'id_product');

        $inserted = 0;
        $now = now();
        foreach ($products->chunk(self::CHUNK) as $chunk) {
            $rows = [];
            foreach ($chunk as $product) {
                if (isset($alreadyDone[$product->id])) {
                    continue;
                }
                $rows[] = [
                    'id_product' => $product->id,
                    'price_purchase' => (float) $product->price_purchase,
                    'percentage_min' => (float) $product->percentage_min,
                    'percentage_may' => (float) $product->percentage_may,
                    'price_min' => (float) $product->price_min,
                    'price_unit' => (float) $product->price_unit,
                    'valid_from' => $this->currentStateDate($product, $lastEntry->get($product->id), $now),
                    'source' => ProductPriceSource::BACKFILL,
                    'is_approximate' => false,
                    'id_user' => null,
                    'id_stock_detail' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if ($rows) {
                ProductPrice::insert($rows);
                $inserted += count($rows);
            }
        }

        return $inserted;
    }

    /**
     * La más reciente entre la última edición del producto y su último ingreso,
     * para que la fila de estado actual quede primera en el historial.
     */
    private function currentStateDate($product, $lastEntry, $now): string
    {
        $candidates = array_filter([
            $product->updated_at ? $product->updated_at->toDateTimeString() : null,
            $product->created_at ? $product->created_at->toDateTimeString() : null,
            $lastEntry ? (string) $lastEntry : null,
        ]);

        return $candidates ? max($candidates) : $now->toDateTimeString();
    }
}
