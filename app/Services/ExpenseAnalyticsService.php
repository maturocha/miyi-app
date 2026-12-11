<?php

namespace App\Services;

use App\Models\Enums\ExpenseCategory;
use Illuminate\Support\Facades\DB;

/**
 * Analytics de gastos (GET /analytics/expenses). Filtra por expenses.date.
 * Una query agrupada por dimensión (scope, categoría, día, medio de pago); los meses
 * salen de agrupar por día en PHP. Sin N+1.
 */
class ExpenseAnalyticsService
{
    /**
     * @param array{from:string,to:string,delivery_id:?int,scope:?string} $filters
     * @return array
     */
    public function report(array $filters): array
    {
        $byScope = $this->byScope($filters);
        $total = round(array_sum($byScope), 2);

        return [
            'meta' => [
                'from' => $filters['from'],
                'to' => $filters['to'],
            ],
            'total' => $total,
            'by_category' => $this->byCategory($filters),
            'by_month' => $this->byMonth($filters),
            'by_payment_method' => $this->byPaymentMethod($filters),
            'by_scope' => [
                'general' => round($byScope['general'], 2),
                'delivery' => round($byScope['delivery'], 2),
            ],
        ];
    }

    /**
     * @return array{general:float,delivery:float}
     */
    private function byScope(array $filters): array
    {
        $rows = $this->base($filters)
            ->select([
                DB::raw("CASE WHEN delivery_id IS NULL THEN 'general' ELSE 'delivery' END AS scope"),
                DB::raw('SUM(amount) AS total'),
            ])
            ->groupBy('scope')
            ->get();

        $byScope = ['general' => 0.0, 'delivery' => 0.0];
        foreach ($rows as $row) {
            $byScope[$row->scope] = (float) $row->total;
        }

        return $byScope;
    }

    /**
     * Solo categorías con gastos en el rango, de mayor a menor total.
     */
    private function byCategory(array $filters): array
    {
        $rows = $this->base($filters)
            ->select([
                'category',
                DB::raw('SUM(amount) AS total'),
                DB::raw('COUNT(*) AS count'),
            ])
            ->groupBy('category')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'key' => $row->category,
                'label' => ExpenseCategory::label((string) $row->category) ?? (string) $row->category,
                'total' => round((float) $row->total, 2),
                'count' => (int) $row->count,
            ];
        }

        usort($out, function ($a, $b) {
            return $b['total'] <=> $a['total'];
        });

        return $out;
    }

    /**
     * Total por mes calendario (YYYY-MM), en orden ascendente. Solo meses con gastos.
     */
    private function byMonth(array $filters): array
    {
        $rows = $this->base($filters)
            ->select([
                'date',
                DB::raw('SUM(amount) AS total'),
            ])
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $months = [];
        foreach ($rows as $row) {
            $month = substr((string) $row->date, 0, 7);
            $months[$month] = ($months[$month] ?? 0) + (float) $row->total;
        }

        ksort($months);

        $out = [];
        foreach ($months as $month => $total) {
            $out[] = ['month' => $month, 'total' => round($total, 2)];
        }

        return $out;
    }

    /**
     * Solo medios con gastos en el rango, de mayor a menor total.
     */
    private function byPaymentMethod(array $filters): array
    {
        $rows = $this->base($filters)
            ->select([
                'payment_method',
                DB::raw('SUM(amount) AS total'),
            ])
            ->groupBy('payment_method')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'key' => $row->payment_method,
                'total' => round((float) $row->total, 2),
            ];
        }

        usort($out, function ($a, $b) {
            return $b['total'] <=> $a['total'];
        });

        return $out;
    }

    /**
     * Query base: rango por date, y opcionalmente reparto y scope (mismo criterio que GET /expenses).
     */
    private function base(array $filters)
    {
        $q = DB::table('expenses')
            ->whereBetween('date', [$filters['from'], $filters['to']]);

        if (!empty($filters['delivery_id'])) {
            $q->where('delivery_id', (int) $filters['delivery_id']);
        }

        if (($filters['scope'] ?? null) === 'general') {
            $q->whereNull('delivery_id');
        } elseif (($filters['scope'] ?? null) === 'delivery') {
            $q->whereNotNull('delivery_id');
        }

        return $q;
    }
}
