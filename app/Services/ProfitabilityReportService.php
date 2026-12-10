<?php

namespace App\Services;

use App\Models\Enums\OrderStatus;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Rentabilidad por producto en un período (GET /reports/profitability).
 * Fórmulas y reglas: docs/module/orders/rentabilidad.md.
 *
 * - Solo pedidos con orders.status = delivered y orders.date en [from, to].
 * - Cantidad: weight en productos por peso (type_product = 'w' y weight > 0),
 *   si no quantity. Es la misma que usa calculateFinalPrice para price_final.
 * - Ingreso de la línea: price_final × (1 − orders.discount / 100) (el
 *   descuento general del pedido prorrateado por importe de línea). El envío
 *   (delivery_cost) queda afuera.
 * - Costo de la línea: cost_unit × cantidad.
 * - Las líneas sin cost_unit se excluyen y se informan aparte.
 *
 * Todo se agrega en SQL: una query por producto y otra para las excluidas.
 */
class ProfitabilityReportService
{
    /**
     * Ingreso de una línea (SQL). Lo usan este reporte y la tab Productos de
     * finanzas (FinanceDashboardService): no duplicar la fórmula en otro lado.
     * price_final ya trae el descuento de la línea; solo se aplica el general
     * del pedido.
     */
    public const REVENUE_SQL = 'od.price_final * (1 - COALESCE(o.discount, 0) / 100.0)';

    public function report(array $filters): array
    {
        $quantity = "CASE WHEN p.type_product = 'w' AND od.weight > 0 THEN od.weight ELSE od.quantity END";
        $revenue = self::REVENUE_SQL;

        $rows = $this->baseQuery($filters)
            ->leftJoin('categories as cat', function ($join) {
                $join->on('cat.id', '=', 'p.id_category')->whereNull('cat.deleted_at');
            })
            ->whereNotNull('od.cost_unit')
            ->groupBy('p.id', 'p.name', 'p.type_product', 'cat.id', 'cat.name')
            ->select([
                'p.id as id_product',
                'p.name as product_name',
                'p.type_product',
                'cat.id as id_category',
                'cat.name as category',
                DB::raw('COUNT(*) as line_count'),
                DB::raw("SUM($quantity) as quantity"),
                DB::raw("SUM($revenue) as revenue"),
                DB::raw("SUM(od.cost_unit * ($quantity)) as cost"),
            ])
            ->get();

        $products = [];
        $totals = ['lines' => 0, 'revenue' => 0.0, 'cost' => 0.0];
        foreach ($rows as $row) {
            $revenueValue = (float) $row->revenue;
            $costValue = (float) $row->cost;
            $totals['lines'] += (int) $row->line_count;
            $totals['revenue'] += $revenueValue;
            $totals['cost'] += $costValue;

            $isWeight = $row->type_product === 'w';
            $products[] = array_merge([
                'id_product' => (int) $row->id_product,
                'product_name' => $row->product_name,
                'type_product' => $row->type_product,
                'unit' => $isWeight ? 'kg' : 'u',
                'id_category' => $row->id_category !== null ? (int) $row->id_category : null,
                'category' => $row->category,
                'lines' => (int) $row->line_count,
                'quantity' => round((float) $row->quantity, 2),
            ], $this->amounts($revenueValue, $costValue));
        }

        usort($products, function (array $a, array $b) {
            if ($a['revenue'] !== $b['revenue']) {
                return $b['revenue'] <=> $a['revenue'];
            }
            return strcmp((string) $a['product_name'], (string) $b['product_name']);
        });

        $excluded = $this->baseQuery($filters)
            ->whereNull('od.cost_unit')
            ->selectRaw("COUNT(*) as line_count, COALESCE(SUM($revenue), 0) as revenue")
            ->first();

        return [
            'meta' => [
                'from' => $filters['from'],
                'to' => $filters['to'],
                'id_product' => $filters['id_product'],
                'id_category' => $filters['id_category'],
                'order_status' => OrderStatus::DELIVERED,
            ],
            'products' => $products,
            'totals' => array_merge(['lines' => $totals['lines']], $this->amounts($totals['revenue'], $totals['cost'])),
            'excluded' => [
                'lines_without_cost' => (int) $excluded->line_count,
                'revenue' => round((float) $excluded->revenue, 2),
            ],
        ];
    }

    /**
     * Líneas de pedidos entregados en el período, con los filtros opcionales.
     * orders.date es DATE; el límite superior es exclusivo (to + 1 día) para
     * que funcione igual si la columna tuviera hora.
     */
    private function baseQuery(array $filters): Builder
    {
        $q = DB::table('order_details as od')
            ->join('orders as o', 'o.id', '=', 'od.id_order')
            ->join('products as p', 'p.id', '=', 'od.id_product')
            ->where('o.status', OrderStatus::DELIVERED)
            ->where('o.date', '>=', $filters['from'])
            ->where('o.date', '<', Carbon::parse($filters['to'])->addDay()->toDateString());

        if ($filters['id_product'] !== null) {
            $q->where('od.id_product', $filters['id_product']);
        }
        if ($filters['id_category'] !== null) {
            $q->where('p.id_category', $filters['id_category']);
        }

        return $q;
    }

    private function amounts(float $revenue, float $cost): array
    {
        $margin = $revenue - $cost;

        return [
            'revenue' => round($revenue, 2),
            'cost' => round($cost, 2),
            'margin' => round($margin, 2),
            // null si no hubo ingresos (no hay % sobre 0).
            'margin_pct' => abs($revenue) > 0.00001 ? round($margin / $revenue * 100, 2) : null,
        ];
    }
}
