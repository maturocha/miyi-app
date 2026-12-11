<?php

namespace App\Services;

use App\Models\Enums\OrderStatus;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

class FinanceDashboardService
{
    /** Nombre de categoría para líneas de productos sin categoría (o categoría borrada). */
    private const SIN_CATEGORIA = 'Sin categoria';

    /**
     * Estados de pedido que no cuentan como venta en los KPIs de finanzas
     * (decisión del dueño). Los demás estados sí cuentan.
     */
    private const ESTADOS_SIN_VENTA = [OrderStatus::CANCELLED, OrderStatus::FAILED];

    public function dashboard(array $filters): array
    {
        $dateFrom = $filters['date_from'];
        $dateTo = $filters['date_to'];

        // Cobrado por zona: se reutiliza para el KPI total (las filas por zona particionan
        // las mismas entradas y los montos son DECIMAL, así que la suma es exacta).
        $collectedByZone = $this->collectionsByZone($dateFrom, $dateTo, $filters);

        $curr = $this->computeAggregates($filters, $dateFrom, $dateTo, $collectedByZone);

        $kpis = $this->buildKpis($curr);
        $series = $this->buildSeries($filters, $dateFrom, $dateTo);
        $breakdowns = $this->buildBreakdowns($filters, $dateFrom, $dateTo, $collectedByZone);
        $recaudacionesRows = $this->buildRecaudacionesRows($filters, $dateFrom, $dateTo);
        $topCustomers = $this->topCustomers($dateFrom, $dateTo, $filters);

        return [
            'meta' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'kpis' => $kpis,
            'series' => $series,
            'breakdowns' => $breakdowns,
            'recaudaciones_rows' => $recaudacionesRows,
            'top_customers' => $topCustomers,
        ];
    }

    private function topCustomers(string $dateFrom, string $dateTo, array $filters, int $limit = 10): array
    {
        $rows = $this->sinPedidosNoVendidos($this->ordersQuery($dateFrom, $dateTo, $filters))
            ->select([
                'c.id as customer_id',
                'c.name as customer_name',
                DB::raw('COALESCE(SUM(o.total), 0) as sold_total'),
                DB::raw('COUNT(DISTINCT o.id) as orders_count'),
            ])
            ->groupBy('c.id', 'c.name')
            ->orderByDesc(DB::raw('SUM(o.total)'))
            ->limit($limit)
            ->get();

        return array_map(function ($r) {
            return [
                'customer_id' => (int) $r->customer_id,
                'customer_name' => $r->customer_name,
                'sold_total' => $this->round2((float) $r->sold_total),
                'orders_count' => (int) $r->orders_count,
            ];
        }, $rows->all());
    }

    public function rowDetail(array $filters): array
    {
        $dateFrom = $filters['date_from'];
        $dateTo = $filters['date_to'];
        $ownerUserId = $filters['owner_user_id'];
        $zoneId = $filters['zone_id'];
        $customerId = $filters['customer_id'];
        $paymentMethod = $filters['payment_method'];
        $collectionStatus = $filters['collection_status'];

        $page = max(1, (int) $filters['page']);
        $perPage = min(100, max(1, (int) $filters['per_page']));

        $entriesQuery = $this->baseCollectionsQuery($dateFrom, $dateTo, [
            'owner_user_id' => $ownerUserId,
            'zone_id' => $zoneId,
            'customer_id' => $customerId,
            'payment_method' => $paymentMethod,
            'collection_status' => $collectionStatus,
        ])->orderByDesc('ae.occurred_at');

        $total = (clone $entriesQuery)->count(DB::raw('distinct ae.id'));

        $rows = $entriesQuery
            ->select([
                'ae.id',
                'ae.customer_id',
                'ae.type',
                'ae.direction',
                'ae.amount',
                'ae.occurred_at',
                'ae.notes',
                'ae.source_type',
                'ae.source_id',
                'ae.validation_status',
                'c.name as customer_name',
                DB::raw('COALESCE(pms.total_lines, ae.amount) as amount_effective'),
            ])
            ->leftJoinSub($this->paymentMethodsSubquery($dateFrom, $dateTo), 'pms', function ($join) {
                $join->on('pms.account_entry_id', '=', 'ae.id');
            })
            ->forPage($page, $perPage)
            ->get();

        // Orders associated (best-effort): for owner filter, pull orders in deliveries of the period.
        $orders = [];
        if ($ownerUserId || $zoneId) {
            $orders = $this->ordersQuery($dateFrom, $dateTo, [
                'owner_user_id' => $ownerUserId,
                'zone_id' => $zoneId,
                'customer_id' => $customerId,
            ])
                ->select([
                    'o.id',
                    'o.date',
                    'o.total',
                    'c.name as customer_name',
                    'z.id as zone_id',
                    'z.name as zone_name',
                ])
                ->orderByDesc('o.date')
                ->limit(200)
                ->get();
        }

        return [
            'meta' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'page' => $page,
                'per_page' => $perPage,
                'total' => (int) $total,
            ],
            'entries' => $rows,
            'orders' => $orders,
        ];
    }

    private function computeAggregates(array $filters, string $dateFrom, string $dateTo, $collectedByZone): array
    {
        $sold = $this->sinPedidosNoVendidos($this->ordersQuery($dateFrom, $dateTo, $filters))
            ->select([
                DB::raw('COUNT(DISTINCT o.id) as orders_count'),
                DB::raw('COALESCE(SUM(o.total), 0) as sold_total'),
            ])
            ->first();

        // Mismo resultado que collectionsTotals() sin otra query: suma en centavos enteros para no acumular error de float.
        $collectedCents = 0;
        foreach ($collectedByZone as $row) {
            $collectedCents += (int) round((float) $row->collected_total * 100);
        }

        $soldTotal = $this->round2((float) ($sold ? $sold->sold_total : 0));
        $ordersCount = (int) ($sold ? $sold->orders_count : 0);
        $collectedTotal = $this->round2($collectedCents / 100);

        return [
            'sold_total' => $soldTotal,
            'orders_count' => $ordersCount,
            'collected_total' => $collectedTotal,
        ];
    }

    private function buildKpis(array $curr): array
    {
        return [
            'sold_total' => ['value' => $this->round2((float) $curr['sold_total'])],
            'collected_total' => ['value' => $this->round2((float) $curr['collected_total'])],
            'orders_count' => ['value' => (int) $curr['orders_count']],
        ];
    }

    private function buildSeries(array $filters, string $dateFrom, string $dateTo): array
    {
        $soldByDay = $this->sinPedidosNoVendidos($this->ordersQuery($dateFrom, $dateTo, $filters))
            ->select([
                DB::raw("DATE(o.date) as day"),
                DB::raw('COALESCE(SUM(o.total), 0) as sold'),
            ])
            ->groupBy(DB::raw('DATE(o.date)'))
            ->pluck('sold', 'day')
            ->toArray();

        $collectedByDay = $this->collectionsByDay($dateFrom, $dateTo, $filters);

        $period = CarbonPeriod::create($dateFrom, $dateTo);
        $rows = [];
        foreach ($period as $d) {
            $day = $d->format('Y-m-d');
            $rows[] = [
                'date' => $day,
                'sold' => $this->round2((float) ($soldByDay[$day] ?? 0)),
                'collected' => $this->round2((float) ($collectedByDay[$day] ?? 0)),
            ];
        }

        return [
            'daily_sales_vs_collections' => $rows,
        ];
    }

    private function buildBreakdowns(array $filters, string $dateFrom, string $dateTo, $collectedByZone): array
    {
        $byPaymentMethod = $this->collectionsByPaymentMethod($dateFrom, $dateTo, $filters);
        $byZone = $this->breakdownByZone($dateFrom, $dateTo, $filters, $collectedByZone);

        return [
            'by_payment_method' => $byPaymentMethod,
            'by_zone' => $byZone,
        ];
    }

    private function breakdownByZone(string $dateFrom, string $dateTo, array $filters, $collected): array
    {
        $sold = $this->sinPedidosNoVendidos($this->ordersQuery($dateFrom, $dateTo, $filters))
            ->select([
                'z.id as zone_id',
                'z.name as zone_name',
                DB::raw('COALESCE(SUM(o.total), 0) as sold_total'),
                DB::raw('COUNT(DISTINCT o.id) as orders_count'),
            ])
            ->groupBy('z.id', 'z.name')
            ->get();

        $collectedMap = [];
        foreach ($collected as $row) {
            $collectedMap[(int) $row->zone_id] = (float) $row->collected_total;
        }

        $rows = [];
        foreach ($sold as $row) {
            $zoneId = (int) $row->zone_id;
            $soldTotal = $this->round2((float) $row->sold_total);
            $colTotal = $this->round2((float) ($collectedMap[$zoneId] ?? 0));
            $rows[] = [
                'zone_id' => $zoneId,
                'zone_name' => $row->zone_name,
                'orders_count' => (int) $row->orders_count,
                'sold_total' => $soldTotal,
                'collected_total' => $colTotal,
                'pending_total' => max(0, $soldTotal - $colTotal),
                'efficiency' => $soldTotal > 0 ? ($colTotal / $soldTotal) : 0,
            ];
        }

        // Also include zones that only have collections (no sales in range)
        foreach ($collected as $row) {
            $zoneId = (int) $row->zone_id;
            $exists = false;
            foreach ($rows as $r) {
                if ((int) $r['zone_id'] === $zoneId) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $rows[] = [
                    'zone_id' => $zoneId,
                    'zone_name' => $row->zone_name,
                    'orders_count' => 0,
                    'sold_total' => 0,
                    'collected_total' => $this->round2((float) $row->collected_total),
                    'pending_total' => 0,
                    'efficiency' => 0,
                ];
            }
        }

        usort($rows, function ($a, $b) {
            return ($b['sold_total'] <=> $a['sold_total']);
        });

        return $rows;
    }

    private function buildTableRows(array $filters, string $dateFrom, string $dateTo): array
    {
        // Group by zone + delivery owner (repartidor). Source of sales: orders linked to deliveries in range.
        $q = DB::table('delivery_orders as do')
            ->join('deliveries as d', 'd.id', '=', 'do.delivery_id')
            ->join('orders as o', 'o.id', '=', 'do.order_id')
            ->join('customers as c', 'c.id', '=', 'o.id_customer')
            ->join('neighborhoods as n', 'n.id', '=', 'c.id_neighborhood')
            ->join('zones as z', 'z.id', '=', 'n.id_zone')
            ->join('users as u', 'u.id', '=', 'd.owner_user_id')
            ->whereBetween('d.delivery_date', [$dateFrom, $dateTo]);

        if (!empty($filters['zone_id'])) {
            $q->where('z.id', (int) $filters['zone_id']);
        }
        if (!empty($filters['owner_user_id'])) {
            $q->where('d.owner_user_id', (int) $filters['owner_user_id']);
        }
        if (!empty($filters['customer_id'])) {
            $q->where('o.id_customer', (int) $filters['customer_id']);
        }

        $soldRows = $this->sinPedidosNoVendidos($q)
            ->select([
                'z.id as zone_id',
                'z.name as zone_name',
                'u.id as owner_user_id',
                'u.name as owner_name',
                DB::raw('COUNT(DISTINCT o.id) as orders_count'),
                DB::raw('COALESCE(SUM(o.total), 0) as sold_total'),
            ])
            ->groupBy('z.id', 'z.name', 'u.id', 'u.name')
            ->get();

        $collectionsRows = $this->collectionsByZoneAndOwner($dateFrom, $dateTo, $filters);
        $colMap = [];
        foreach ($collectionsRows as $r) {
            $key = (int) $r->zone_id . ':' . (int) $r->owner_user_id;
            $colMap[$key] = [
                'collected_total' => (float) $r->collected_total,
                'last_collected_at' => $r->last_collected_at,
            ];
        }

        $rows = [];
        foreach ($soldRows as $r) {
            $key = (int) $r->zone_id . ':' . (int) $r->owner_user_id;
            $soldTotal = (float) $r->sold_total;
            $collectedTotal = isset($colMap[$key]) ? (float) $colMap[$key]['collected_total'] : 0.0;
            $last = isset($colMap[$key]) ? $colMap[$key]['last_collected_at'] : null;
            $rows[] = [
                'zone_id' => (int) $r->zone_id,
                'zone_name' => $r->zone_name,
                'owner_user_id' => (int) $r->owner_user_id,
                'owner_name' => $r->owner_name,
                'orders_count' => (int) $r->orders_count,
                'sold_total' => $soldTotal,
                'collected_total' => $collectedTotal,
                'last_collected_at' => $last,
            ];
        }

        usort($rows, function ($a, $b) {
            return ($b['sold_total'] <=> $a['sold_total']);
        });

        return $rows;
    }

    private function ordersQuery(string $dateFrom, string $dateTo, array $filters)
    {
        $q = DB::table('orders as o')
            ->join('customers as c', 'c.id', '=', 'o.id_customer')
            ->join('neighborhoods as n', 'n.id', '=', 'c.id_neighborhood')
            ->join('zones as z', 'z.id', '=', 'n.id_zone')
            ->whereBetween('o.date', [$dateFrom, $dateTo]);

        if (!empty($filters['zone_id'])) {
            $q->where('z.id', (int) $filters['zone_id']);
        }
        if (!empty($filters['customer_id'])) {
            $q->where('o.id_customer', (int) $filters['customer_id']);
        }

        // Optional owner filter: align with Recaudaciones table semantics (orders.id_user)
        if (!empty($filters['owner_user_id'])) {
            $ownerId = (int) $filters['owner_user_id'];
            $q->where('o.id_user', $ownerId);
        }

        return $q;
    }

    /**
     * Deja afuera los pedidos cancelados o fallidos de un query que suma
     * orders.total (ventas). Solo toca ventas: las cobranzas (account_entries)
     * no dependen del estado del pedido. NULL cuenta como venta.
     */
    private function sinPedidosNoVendidos($q)
    {
        return $q->where(function ($w) {
            $w->whereNull('o.status')->orWhereNotIn('o.status', self::ESTADOS_SIN_VENTA);
        });
    }

    /**
     * Total de gastos (tabla expenses) con fecha expenses.date en [dateFrom, dateTo].
     * Incluye gastos generales (sin reparto). Con filtro de encargado solo cuentan los
     * gastos de repartos de ese encargado (los generales no tienen encargado).
     *
     * Hoy no lo consume dashboard(): la respuesta no expone gastos. Queda público para
     * los totales por mes y las comparaciones con el cálculo anterior (deliveries.expenses_amount).
     */
    public function expensesTotal(string $dateFrom, string $dateTo, array $filters): float
    {
        $q = DB::table('expenses as e')
            ->leftJoin('deliveries as d', 'd.id', '=', 'e.delivery_id')
            ->whereBetween('e.date', [$dateFrom, $dateTo]);

        if (!empty($filters['owner_user_id'])) {
            $q->where('d.owner_user_id', (int) $filters['owner_user_id']);
        }

        $total = $q->sum('e.amount');
        return (float) ($total ?: 0);
    }

    private function paymentMethodsSubquery(string $dateFrom, string $dateTo)
    {
        $fromTs = Carbon::parse($dateFrom)->startOfDay()->format('Y-m-d H:i:s');
        $toTs = Carbon::parse($dateTo)->endOfDay()->format('Y-m-d H:i:s');

        // Sum payment method lines per entry (for filtering and breakdowns).
        // Acotada a las entradas del rango con el mismo criterio que las queries externas
        // que la joinean (occurred_at + payment/credit), para no agrupar toda la tabla.
        return DB::table('account_entry_payment_methods as aepm')
            ->select([
                'aepm.account_entry_id',
                DB::raw('SUM(aepm.amount) as total_lines'),
            ])
            ->whereIn('aepm.account_entry_id', function ($sub) use ($fromTs, $toTs) {
                $sub->select('ae_r.id')
                    ->from('account_entries as ae_r')
                    ->whereBetween('ae_r.occurred_at', [$fromTs, $toTs])
                    ->where('ae_r.type', 'payment')
                    ->where('ae_r.direction', 'credit');
            })
            ->groupBy('aepm.account_entry_id');
    }

    private function baseCollectionsQuery(string $dateFrom, string $dateTo, array $filters)
    {
        $fromTs = Carbon::parse($dateFrom)->startOfDay()->format('Y-m-d H:i:s');
        $toTs = Carbon::parse($dateTo)->endOfDay()->format('Y-m-d H:i:s');

        $q = DB::table('account_entries as ae')
            ->join('customers as c', 'c.id', '=', 'ae.customer_id')
            ->join('neighborhoods as n', 'n.id', '=', 'c.id_neighborhood')
            ->join('zones as z', 'z.id', '=', 'n.id_zone')
            ->whereBetween('ae.occurred_at', [$fromTs, $toTs])
            ->where('ae.type', 'payment')
            ->where('ae.direction', 'credit');

        if (!empty($filters['customer_id'])) {
            $q->where('ae.customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['zone_id'])) {
            $q->where('z.id', (int) $filters['zone_id']);
        }
        if (!empty($filters['collection_status'])) {
            $q->where('ae.validation_status', $filters['collection_status']);
        }

        // Optional owner filter: align with orders.id_user (best-effort).
        // Notes:
        // - For delivery_orders entries: ae.source_id points to delivery_orders.id
        // - For delivery entries: ae.source_id points to deliveries.id (we map to its delivery_orders)
        // - Manual entries without mapping are excluded when owner filter is present.
        if (!empty($filters['owner_user_id'])) {
            $ownerId = (int) $filters['owner_user_id'];
            $q->where(function ($w) use ($ownerId) {
                $w->whereExists(function ($sub) use ($ownerId) {
                    $sub->select(DB::raw(1))
                        ->from('delivery_orders as do1')
                        ->join('orders as o1', 'o1.id', '=', 'do1.order_id')
                        ->whereColumn('do1.id', 'ae.source_id')
                        ->where('ae.source_type', '=', 'delivery_orders')
                        ->where('o1.id_user', '=', $ownerId);
                })->orWhereExists(function ($sub) use ($ownerId) {
                    $sub->select(DB::raw(1))
                        ->from('delivery_orders as do2')
                        ->join('orders as o2', 'o2.id', '=', 'do2.order_id')
                        ->whereColumn('do2.delivery_id', 'ae.source_id')
                        ->where('ae.source_type', '=', 'delivery')
                        ->where('o2.id_user', '=', $ownerId);
                });
            });
        }

        if (!empty($filters['payment_method'])) {
            $q->join('account_entry_payment_methods as aepm_filter', 'aepm_filter.account_entry_id', '=', 'ae.id')
              ->where('aepm_filter.payment_method', $filters['payment_method']);
        }

        return $q;
    }

    private function collectionsTotals(string $dateFrom, string $dateTo, array $filters): array
    {
        $q = $this->baseCollectionsQuery($dateFrom, $dateTo, $filters);

        // If filtering by payment_method, sum method lines; otherwise use lines when present, fallback to entry amount.
        if (!empty($filters['payment_method'])) {
            $total = $q->sum('aepm_filter.amount');
            return ['total' => $this->round2((float) ($total ?: 0))];
        }

        $sub = $this->paymentMethodsSubquery($dateFrom, $dateTo);
        $totalRow = $q
            ->leftJoinSub($sub, 'pms', function ($join) {
                $join->on('pms.account_entry_id', '=', 'ae.id');
            })
            ->select([DB::raw('COALESCE(SUM(COALESCE(pms.total_lines, ae.amount)), 0) as total')])
            ->first();

        return ['total' => $this->round2((float) ($totalRow ? $totalRow->total : 0))];
    }

    private function collectionsByDay(string $dateFrom, string $dateTo, array $filters): array
    {
        $q = $this->baseCollectionsQuery($dateFrom, $dateTo, $filters);

        if (!empty($filters['payment_method'])) {
            $rows = $q
                ->select([
                    DB::raw("DATE(ae.occurred_at) as day"),
                    DB::raw('COALESCE(SUM(aepm_filter.amount), 0) as collected'),
                ])
                ->groupBy(DB::raw('DATE(ae.occurred_at)'))
                ->get();
        } else {
            $sub = $this->paymentMethodsSubquery($dateFrom, $dateTo);
            $rows = $q
                ->leftJoinSub($sub, 'pms', function ($join) {
                    $join->on('pms.account_entry_id', '=', 'ae.id');
                })
                ->select([
                    DB::raw("DATE(ae.occurred_at) as day"),
                    DB::raw('COALESCE(SUM(COALESCE(pms.total_lines, ae.amount)), 0) as collected'),
                ])
                ->groupBy(DB::raw('DATE(ae.occurred_at)'))
                ->get();
        }

        $map = [];
        foreach ($rows as $r) {
            $map[$r->day] = $this->round2((float) $r->collected);
        }
        return $map;
    }

    private function collectionsByPaymentMethod(string $dateFrom, string $dateTo, array $filters): array
    {
        $fromTs = Carbon::parse($dateFrom)->startOfDay()->format('Y-m-d H:i:s');
        $toTs = Carbon::parse($dateTo)->endOfDay()->format('Y-m-d H:i:s');

        $q = DB::table('account_entries as ae')
            ->join('account_entry_payment_methods as aepm', 'aepm.account_entry_id', '=', 'ae.id')
            ->join('customers as c', 'c.id', '=', 'ae.customer_id')
            ->join('neighborhoods as n', 'n.id', '=', 'c.id_neighborhood')
            ->join('zones as z', 'z.id', '=', 'n.id_zone')
            ->whereBetween('ae.occurred_at', [$fromTs, $toTs])
            ->where('ae.type', 'payment')
            ->where('ae.direction', 'credit');

        if (!empty($filters['zone_id'])) {
            $q->where('z.id', (int) $filters['zone_id']);
        }
        if (!empty($filters['customer_id'])) {
            $q->where('ae.customer_id', (int) $filters['customer_id']);
        }
        if (!empty($filters['collection_status'])) {
            $q->where('ae.validation_status', $filters['collection_status']);
        }
        if (!empty($filters['owner_user_id'])) {
            $ownerId = (int) $filters['owner_user_id'];
            $q->where(function ($w) use ($ownerId) {
                $w->whereExists(function ($sub) use ($ownerId) {
                    $sub->select(DB::raw(1))
                        ->from('delivery_orders as do1')
                        ->join('orders as o1', 'o1.id', '=', 'do1.order_id')
                        ->whereColumn('do1.id', 'ae.source_id')
                        ->where('ae.source_type', '=', 'delivery_orders')
                        ->where('o1.id_user', '=', $ownerId);
                })->orWhereExists(function ($sub) use ($ownerId) {
                    $sub->select(DB::raw(1))
                        ->from('delivery_orders as do2')
                        ->join('orders as o2', 'o2.id', '=', 'do2.order_id')
                        ->whereColumn('do2.delivery_id', 'ae.source_id')
                        ->where('ae.source_type', '=', 'delivery')
                        ->where('o2.id_user', '=', $ownerId);
                });
            });
        }

        $rows = $q
            ->select([
                'aepm.payment_method',
                DB::raw('COALESCE(SUM(aepm.amount), 0) as total'),
            ])
            ->groupBy('aepm.payment_method')
            ->orderByDesc(DB::raw('SUM(aepm.amount)'))
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'payment_method' => $r->payment_method,
                'total' => $this->round2((float) $r->total),
            ];
        }
        return $out;
    }

    private function collectionsByZone(string $dateFrom, string $dateTo, array $filters)
    {
        $q = $this->baseCollectionsQuery($dateFrom, $dateTo, $filters);

        if (!empty($filters['payment_method'])) {
            return $q
                ->select([
                    'z.id as zone_id',
                    'z.name as zone_name',
                    DB::raw('COALESCE(SUM(aepm_filter.amount), 0) as collected_total'),
                ])
                ->groupBy('z.id', 'z.name')
                ->get();
        }

        $sub = $this->paymentMethodsSubquery($dateFrom, $dateTo);
        return $q
            ->leftJoinSub($sub, 'pms', function ($join) {
                $join->on('pms.account_entry_id', '=', 'ae.id');
            })
            ->select([
                'z.id as zone_id',
                'z.name as zone_name',
                DB::raw('COALESCE(SUM(COALESCE(pms.total_lines, ae.amount)), 0) as collected_total'),
            ])
            ->groupBy('z.id', 'z.name')
            ->get();
    }

    private function collectionsByZoneAndOwner(string $dateFrom, string $dateTo, array $filters)
    {
        $fromTs = Carbon::parse($dateFrom)->startOfDay()->format('Y-m-d H:i:s');
        $toTs = Carbon::parse($dateTo)->endOfDay()->format('Y-m-d H:i:s');

        $ownerFilter = !empty($filters['owner_user_id']) ? (int) $filters['owner_user_id'] : null;
        $zoneFilter = !empty($filters['zone_id']) ? (int) $filters['zone_id'] : null;
        $customerFilter = !empty($filters['customer_id']) ? (int) $filters['customer_id'] : null;
        $collectionStatus = !empty($filters['collection_status']) ? $filters['collection_status'] : null;
        $paymentMethod = !empty($filters['payment_method']) ? $filters['payment_method'] : null;

        $q = DB::table('account_entries as ae')
            ->join('customers as c', 'c.id', '=', 'ae.customer_id')
            ->join('neighborhoods as n', 'n.id', '=', 'c.id_neighborhood')
            ->join('zones as z', 'z.id', '=', 'n.id_zone')
            ->whereBetween('ae.occurred_at', [$fromTs, $toTs])
            ->where('ae.type', 'payment')
            ->where('ae.direction', 'credit')
            ->leftJoin('delivery_orders as do_map', function ($join) {
                $join->on('do_map.id', '=', 'ae.source_id')
                    ->where('ae.source_type', '=', 'delivery_orders');
            })
            ->leftJoin('deliveries as d', function ($join) {
                $join->on('d.id', '=', DB::raw("CASE WHEN ae.source_type='delivery' THEN ae.source_id ELSE do_map.delivery_id END"));
            })
            ->join('users as u', 'u.id', '=', 'd.owner_user_id');

        if ($zoneFilter) $q->where('z.id', $zoneFilter);
        if ($customerFilter) $q->where('ae.customer_id', $customerFilter);
        if ($collectionStatus) $q->where('ae.validation_status', $collectionStatus);
        if ($ownerFilter) $q->where('d.owner_user_id', $ownerFilter);

        if ($paymentMethod) {
            $q->join('account_entry_payment_methods as aepm', 'aepm.account_entry_id', '=', 'ae.id')
              ->where('aepm.payment_method', $paymentMethod);
            return $q
                ->select([
                    'z.id as zone_id',
                    'u.id as owner_user_id',
                    DB::raw('COALESCE(SUM(aepm.amount), 0) as collected_total'),
                    DB::raw('MAX(ae.occurred_at) as last_collected_at'),
                ])
                ->groupBy('z.id', 'u.id')
                ->get();
        }

        $sub = $this->paymentMethodsSubquery($dateFrom, $dateTo);
        return $q
            ->leftJoinSub($sub, 'pms', function ($join) {
                $join->on('pms.account_entry_id', '=', 'ae.id');
            })
            ->select([
                'z.id as zone_id',
                'u.id as owner_user_id',
                DB::raw('COALESCE(SUM(COALESCE(pms.total_lines, ae.amount)), 0) as collected_total'),
                DB::raw('MAX(ae.occurred_at) as last_collected_at'),
            ])
            ->groupBy('z.id', 'u.id')
            ->get();
    }

    /**
     * Tabla estilo Recaudaciones V1: montos vendidos agrupados por zona y vendedor (users.id = orders.id_user)
     * pero para rango de fechas. Mantiene el shape compatible con el front viejo.
     */
    private function buildRecaudacionesRows(array $filters, string $dateFrom, string $dateTo)
    {
        $q = DB::table('orders as o')
            ->join('customers as c', 'c.id', '=', 'o.id_customer')
            ->join('neighborhoods as n', 'n.id', '=', 'c.id_neighborhood')
            ->join('zones as z', 'z.id', '=', 'n.id_zone')
            ->join('users as u', 'u.id', '=', 'o.id_user')
            ->whereBetween('o.date', [$dateFrom, $dateTo]);

        if (!empty($filters['zone_id'])) {
            $q->where('z.id', (int) $filters['zone_id']);
        }
        if (!empty($filters['owner_user_id'])) {
            // En esta tabla, owner_user_id representa el vendedor/repartidor seleccionado en el filtro de UI.
            // Mapeamos directo al usuario asociado al pedido.
            $q->where('u.id', (int) $filters['owner_user_id']);
        }
        if (!empty($filters['customer_id'])) {
            $q->where('o.id_customer', (int) $filters['customer_id']);
        }

        return $this->sinPedidosNoVendidos($q)
            ->select([
                'z.id as zone_id',
                'z.name as zone',
                'u.id as id_user',
                'u.name as name_user',
                DB::raw('ROUND(SUM(o.total), 2) as total'),
            ])
            ->groupBy('z.id', 'z.name', 'u.id', 'u.name')
            ->orderBy('z.id', 'asc')
            ->orderBy('u.id', 'asc')
            ->get();
    }

    public function productsBreakdown(array $filters): array
    {
        $dateFrom = $filters['date_from'];
        $dateTo = $filters['date_to'];

        return [
            'meta' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'by_product' => $this->byProduct($filters, $dateFrom, $dateTo),
            'by_category' => $this->byCategory($filters, $dateFrom, $dateTo),
        ];
    }

    /**
     * Líneas de pedidos entregados en el período, con los filtros opcionales.
     * Mismo criterio de estado y fechas que ProfitabilityReportService: solo
     * orders.status = delivered y orders.date en [from, to] (límite superior
     * exclusivo, to + 1 día, por si la columna tuviera hora).
     *
     * Categoría, cliente, barrio y zona son LEFT JOIN: una línea sin
     * categoría (producto sin id_category o categoría borrada) o de un cliente
     * sin barrio/zona no se pierde. Los filtros por zona y por categoría se
     * aplican con WHERE sobre z.id y p.id_category, así que excluyen esas líneas
     * solo cuando se filtra por ellas.
     */
    private function orderDetailsQuery(string $dateFrom, string $dateTo, array $filters)
    {
        $q = DB::table('order_details as od')
            ->join('orders as o', 'o.id', '=', 'od.id_order')
            ->join('products as p', 'p.id', '=', 'od.id_product')
            ->leftJoin('categories as cat', function ($join) {
                $join->on('cat.id', '=', 'p.id_category')->whereNull('cat.deleted_at');
            })
            ->leftJoin('customers as c', 'c.id', '=', 'o.id_customer')
            ->leftJoin('neighborhoods as n', 'n.id', '=', 'c.id_neighborhood')
            ->leftJoin('zones as z', 'z.id', '=', 'n.id_zone')
            ->where('o.status', OrderStatus::DELIVERED)
            ->where('o.date', '>=', $dateFrom)
            ->where('o.date', '<', Carbon::parse($dateTo)->addDay()->toDateString());

        if (!empty($filters['zone_id'])) {
            $q->where('z.id', (int) $filters['zone_id']);
        }
        if (!empty($filters['customer_id'])) {
            $q->where('o.id_customer', (int) $filters['customer_id']);
        }
        if (!empty($filters['owner_user_id'])) {
            $q->where('o.id_user', (int) $filters['owner_user_id']);
        }
        if (!empty($filters['category_id'])) {
            $q->where('p.id_category', (int) $filters['category_id']);
        }
        if (!empty($filters['product_id'])) {
            $q->where('p.id', (int) $filters['product_id']);
        }

        return $q;
    }

    private function byProduct(array $filters, string $dateFrom, string $dateTo): array
    {
        $q = $this->orderDetailsQuery($dateFrom, $dateTo, $filters)
            ->select([
                'p.id as product_id',
                'p.name as product_name',
                'cat.id as category_id',
                'cat.name as category_name',
                DB::raw('SUM(od.quantity) as quantity_sold'),
                DB::raw('SUM(od.weight) as weight_sold'),
                DB::raw('ROUND(SUM(' . ProfitabilityReportService::REVENUE_SQL . '), 2) as revenue_total'),
            ])
            ->groupBy('p.id', 'p.name', 'cat.id', 'cat.name');

        if (!empty($filters['min_quantity'])) {
            $q->havingRaw('SUM(od.quantity) >= ?', [(float) $filters['min_quantity']]);
        }
        if (!empty($filters['max_quantity'])) {
            $q->havingRaw('SUM(od.quantity) <= ?', [(float) $filters['max_quantity']]);
        }

        $rows = $q->orderByDesc(DB::raw('SUM(od.quantity)'))->get();

        return array_map(function ($r) {
            return [
                'product_id' => (int) $r->product_id,
                'product_name' => $r->product_name,
                'category_id' => $r->category_id !== null ? (int) $r->category_id : null,
                'category_name' => $r->category_name ?? self::SIN_CATEGORIA,
                'quantity_sold' => (float) $r->quantity_sold,
                'weight_sold' => (float) $r->weight_sold,
                'revenue_total' => $this->round2((float) $r->revenue_total),
            ];
        }, $rows->all());
    }

    private function byCategory(array $filters, string $dateFrom, string $dateTo): array
    {
        $q = $this->orderDetailsQuery($dateFrom, $dateTo, $filters)
            ->select([
                'cat.id as category_id',
                'cat.name as category_name',
                DB::raw('SUM(od.quantity) as quantity_sold'),
                DB::raw('ROUND(SUM(' . ProfitabilityReportService::REVENUE_SQL . '), 2) as revenue_total'),
            ])
            ->groupBy('cat.id', 'cat.name');

        if (!empty($filters['min_quantity'])) {
            $q->havingRaw('SUM(od.quantity) >= ?', [(float) $filters['min_quantity']]);
        }
        if (!empty($filters['max_quantity'])) {
            $q->havingRaw('SUM(od.quantity) <= ?', [(float) $filters['max_quantity']]);
        }

        $rows = $q->orderByDesc(DB::raw('SUM(od.quantity)'))->get();

        return array_map(function ($r) {
            return [
                'category_id' => $r->category_id !== null ? (int) $r->category_id : null,
                'category_name' => $r->category_name ?? self::SIN_CATEGORIA,
                'quantity_sold' => (float) $r->quantity_sold,
                'revenue_total' => $this->round2((float) $r->revenue_total),
            ];
        }, $rows->all());
    }

    private function round2(float $value): float
    {
        return (float) number_format($value, 2, '.', '');
    }
}

