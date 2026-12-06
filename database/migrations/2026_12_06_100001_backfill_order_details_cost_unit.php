<?php

use App\Models\Enums\ProductPriceSource;
use App\Models\Order_details;
use App\Models\ProductPrice;
use Illuminate\Database\Migrations\Migration;

/**
 * Backfill de order_details.cost_unit para las líneas de pedidos con
 * orders.date >= 2026-11-01 (corte decidido por el dueño). Las anteriores
 * quedan en NULL y el reporte de rentabilidad las excluye.
 *
 * Fecha del pedido: orders.date (DATE; la que usan reportes y filtros, la pone
 * OrdersController@store y se edita en PUT /orders/{id}).
 *
 * Costo de cada línea = price_purchase de la fila de product_prices vigente a la
 * fecha del pedido: la última con DATE(valid_from) <= orders.date (un cambio de
 * costo del mismo día cuenta como vigente; orders.date no tiene hora), en orden
 * valid_from, id. Se ignoran las filas de "estado actual" del backfill de
 * product_prices (source=backfill sin id_stock_detail) fechadas el mismo día en
 * que se crearon: su valid_from no es una fecha real de cambio de precio. Si no
 * hay fila previa a la fecha, se usa la más vieja del producto (si solo existe
 * la fila ignorada, esa). Costo <= 0 o producto sin historial: queda NULL.
 *
 * Requiere product_prices ya backfilleada (2026_12_01_100003, corre antes por
 * orden de nombre).
 *
 * - Lee con Eloquent por lotes (keyset por order_details.id) y escribe con
 *   UPDATE ... WHERE id IN (...) AND cost_unit IS NULL agrupado por costo, sobre
 *   el query builder base: sin eventos del modelo (no re-snapshotea), sin tocar
 *   updated_at, ni totales, ni cargos.
 * - Idempotente: solo toca líneas con cost_unit NULL. Una segunda corrida
 *   completa 0 (las que quedaron NULL por falta de costo se vuelven a evaluar y
 *   siguen NULL).
 * - down() no-op: no se puede distinguir lo que escribió el backfill de los
 *   snapshots tomados por la app después del deploy. Para deshacer todo, el
 *   down() de 2026_12_06_100000 borra la columna.
 */
class BackfillOrderDetailsCostUnit extends Migration
{
    public const CUTOFF = '2026-11-01';

    private const CHUNK = 1000;

    /** @var array<int, array<int, array{date: string, cost: mixed, ignored: bool}>> */
    private $pricesByProduct = [];

    public function up()
    {
        $started = microtime(true);
        $filled = 0;
        $unresolved = 0;
        $lastId = 0;

        do {
            $lines = Order_details::query()
                ->join('orders', 'orders.id', '=', 'order_details.id_order')
                ->where('orders.date', '>=', self::CUTOFF)
                ->whereNull('order_details.cost_unit')
                ->where('order_details.id', '>', $lastId)
                ->orderBy('order_details.id')
                ->limit(self::CHUNK)
                ->get(['order_details.id', 'order_details.id_product', 'orders.date as order_date']);

            if ($lines->isEmpty()) {
                break;
            }
            $lastId = (int) $lines->last()->id;

            $this->loadPrices($lines->pluck('id_product')->unique()->all());

            $idsByCost = [];
            foreach ($lines as $line) {
                $cost = $this->costAt((int) $line->id_product, substr((string) $line->order_date, 0, 10));
                if ($cost === null) {
                    $unresolved++;
                    continue;
                }
                $idsByCost[$cost][] = (int) $line->id;
            }

            foreach ($idsByCost as $cost => $ids) {
                $filled += Order_details::query()
                    ->whereIn('id', $ids)
                    ->whereNull('cost_unit')
                    ->toBase()
                    ->update(['cost_unit' => (string) $cost]);
            }
        } while ($lines->count() === self::CHUNK);

        if (!app()->runningUnitTests()) {
            printf(
                "Backfill cost_unit (pedidos desde %s): %d línea(s) completadas, %d sin costo (quedan NULL), %.2f s.\n",
                self::CUTOFF, $filled, $unresolved, microtime(true) - $started
            );
        }
    }

    public function down()
    {
        // No-op a propósito (ver docblock).
    }

    /**
     * Carga (una vez por producto) su historial ordenado por valid_from, id.
     *
     * @param int[] $productIds
     */
    private function loadPrices(array $productIds): void
    {
        $missing = array_values(array_filter($productIds, function ($id) {
            return !isset($this->pricesByProduct[(int) $id]);
        }));
        if (!$missing) {
            return;
        }

        foreach ($missing as $id) {
            $this->pricesByProduct[(int) $id] = [];
        }

        ProductPrice::query()
            ->whereIn('id_product', $missing)
            ->orderBy('id_product')
            ->orderBy('valid_from')
            ->orderBy('id')
            ->get(['id', 'id_product', 'price_purchase', 'valid_from', 'source', 'id_stock_detail', 'created_at'])
            ->each(function (ProductPrice $row) {
                $validFrom = $row->valid_from ? $row->valid_from->toDateString() : '';
                $createdAt = $row->created_at ? $row->created_at->toDateString() : null;
                $this->pricesByProduct[(int) $row->id_product][] = [
                    'date' => $validFrom,
                    'cost' => $row->price_purchase,
                    'ignored' => $row->source === ProductPriceSource::BACKFILL
                        && $row->id_stock_detail === null
                        && $validFrom === $createdAt,
                ];
            });
    }

    /**
     * Costo vigente a la fecha (Y-m-d) o null si no hay uno utilizable.
     */
    private function costAt(int $productId, string $date): ?string
    {
        $rows = $this->pricesByProduct[$productId] ?? [];
        if (!$rows) {
            return null;
        }

        $chosen = null;
        $oldestCandidate = null;
        foreach ($rows as $row) {
            if ($row['ignored']) {
                continue;
            }
            if ($oldestCandidate === null) {
                $oldestCandidate = $row;
            }
            if ($row['date'] <= $date) {
                $chosen = $row;
            } else {
                break;
            }
        }

        $row = $chosen ?: ($oldestCandidate ?: $rows[0]);

        return Order_details::normalizeCost($row['cost']);
    }
}
