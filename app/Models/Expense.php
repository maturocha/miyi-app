<?php

namespace App\Models;

use App\Models\Enums\ExpenseCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Gasto (módulo de gastos v1). Puede pertenecer a un reparto (delivery_id) o ser
 * general (delivery_id null). Reemplaza a deliveries.expenses_amount como fuente
 * de verdad; la columna queda intacta por compatibilidad. Ver docs/module/gastos.
 *
 * Los resúmenes (totales por scope, categoría, mes y medio de pago) viven acá como
 * métodos estáticos sobre filtered(): los usa GET finance/expenses y
 * FinanceDashboardService::expensesTotal. Una query agrupada por dimensión, sin N+1.
 *
 * Filtros de los resúmenes (mismas claves que finance/dashboard): date_from, date_to
 * (Y-m-d, sobre expenses.date); opcionales: delivery_id, scope (all|general|delivery)
 * y owner_user_id (solo gastos de repartos de ese encargado).
 */
class Expense extends Model
{
    protected $table = 'expenses';

    protected $fillable = [
        'date',
        'amount',
        'category',
        'payment_method',
        'notes',
        'delivery_id',
        'user_id',
    ];

    protected $casts = [
        'date' => 'date',
        'amount' => 'decimal:2',
    ];

    /**
     * Guarda solo la fecha (Y-m-d): sin hora, la comparación por rango en la base es exacta.
     *
     * @param mixed $value
     */
    public function setDateAttribute($value): void
    {
        $this->attributes['date'] = Carbon::parse($value)->format('Y-m-d');
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class, 'delivery_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /* ----------------------------- query scopes ----------------------------- */

    /** Gastos con expenses.date entre $from y $to, ambos inclusive. */
    public function scopeBetweenDates(Builder $query, string $from, string $to): Builder
    {
        return $query->whereBetween('expenses.date', [$from, $to]);
    }

    /** scope = all (sin filtro) | general (sin reparto) | delivery (con reparto). */
    public function scopeScopedTo(Builder $query, string $scope): Builder
    {
        if ($scope === 'general') {
            return $query->whereNull('expenses.delivery_id');
        }
        if ($scope === 'delivery') {
            return $query->whereNotNull('expenses.delivery_id');
        }

        return $query;
    }

    public function scopeOfDelivery(Builder $query, int $deliveryId): Builder
    {
        return $query->where('expenses.delivery_id', $deliveryId);
    }

    /** Gastos de repartos de un encargado. Los generales no tienen encargado, así que quedan afuera. */
    public function scopeOfOwner(Builder $query, int $ownerUserId): Builder
    {
        return $query->whereIn(
            'expenses.delivery_id',
            Delivery::query()->select('id')->where('owner_user_id', $ownerUserId)
        );
    }

    /* ------------------------------ resúmenes ------------------------------- */

    /**
     * Query base de los resúmenes: aplica los filtros con los scopes de arriba.
     *
     * @param array $filters date_from, date_to, y opcionales delivery_id, scope, owner_user_id
     */
    public static function filtered(array $filters): Builder
    {
        return static::query()
            ->betweenDates((string) $filters['date_from'], (string) $filters['date_to'])
            ->scopedTo((string) ($filters['scope'] ?? 'all'))
            ->when(!empty($filters['delivery_id']), function (Builder $q) use ($filters) {
                $q->ofDelivery((int) $filters['delivery_id']);
            })
            ->when(!empty($filters['owner_user_id']), function (Builder $q) use ($filters) {
                $q->ofOwner((int) $filters['owner_user_id']);
            });
    }

    /**
     * Total del filtro (general + reparto). Lo usa FinanceDashboardService::expensesTotal.
     *
     * @param array $filters
     */
    public static function totalAmount(array $filters): float
    {
        return (float) static::filtered($filters)->sum('expenses.amount');
    }

    /**
     * Forma completa de GET finance/expenses (sin meta, que arma el controller).
     * total = by_scope.general + by_scope.delivery = suma de by_category = by_month = by_payment_method.
     *
     * @param array $filters
     * @return array
     */
    public static function summary(array $filters): array
    {
        $byScope = static::totalsByScope($filters);

        return [
            'total' => round($byScope['general'] + $byScope['delivery'], 2),
            'by_category' => static::totalsByCategory($filters),
            'by_month' => static::totalsByMonth($filters),
            'by_payment_method' => static::totalsByPaymentMethod($filters),
            'by_scope' => [
                'general' => round($byScope['general'], 2),
                'delivery' => round($byScope['delivery'], 2),
            ],
        ];
    }

    /**
     * @return array{general:float,delivery:float}
     */
    public static function totalsByScope(array $filters): array
    {
        $rows = static::filtered($filters)->toBase()
            ->select([
                DB::raw("CASE WHEN expenses.delivery_id IS NULL THEN 'general' ELSE 'delivery' END AS scope_key"),
                DB::raw('SUM(expenses.amount) AS total'),
            ])
            ->groupBy('scope_key')
            ->get();

        $byScope = ['general' => 0.0, 'delivery' => 0.0];
        foreach ($rows as $row) {
            $byScope[$row->scope_key] = (float) $row->total;
        }

        return $byScope;
    }

    /**
     * Solo categorías con gastos en el filtro, de mayor a menor total.
     *
     * @return array<int, array{key:string,label:string,total:float,count:int}>
     */
    public static function totalsByCategory(array $filters): array
    {
        $rows = static::filtered($filters)->toBase()
            ->select([
                'expenses.category',
                DB::raw('SUM(expenses.amount) AS total'),
                DB::raw('COUNT(*) AS count'),
            ])
            ->groupBy('expenses.category')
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
     * Total por mes calendario (YYYY-MM), ascendente. Solo meses con gastos.
     * Se agrupa por día en SQL y el mes sale en PHP (una sola query).
     *
     * @return array<int, array{month:string,total:float}>
     */
    public static function totalsByMonth(array $filters): array
    {
        $rows = static::filtered($filters)->toBase()
            ->select([
                'expenses.date',
                DB::raw('SUM(expenses.amount) AS total'),
            ])
            ->groupBy('expenses.date')
            ->orderBy('expenses.date')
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
     * Solo medios de pago con gastos en el filtro, de mayor a menor total.
     *
     * @return array<int, array{key:string,total:float}>
     */
    public static function totalsByPaymentMethod(array $filters): array
    {
        $rows = static::filtered($filters)->toBase()
            ->select([
                'expenses.payment_method',
                DB::raw('SUM(expenses.amount) AS total'),
            ])
            ->groupBy('expenses.payment_method')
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
}
