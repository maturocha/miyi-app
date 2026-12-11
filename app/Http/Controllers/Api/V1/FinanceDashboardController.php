<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Services\FinanceDashboardService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinanceDashboardController extends Controller
{
    const MAX_RANGE_DAYS = 366;

    /** @var FinanceDashboardService */
    protected $service;

    public function __construct(FinanceDashboardService $service)
    {
        // Analytics: admin, ventas y administración (mismo criterio que el menú del front).
        $this->middleware(function ($request, $next) {
            abort_unless(in_array((int) optional($request->user())->role_id, [1, 2, 4], true), 403);
            return $next($request);
        });
        $this->service = $service;
    }

    public function index(Request $request): JsonResponse
    {
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        if (!$dateFrom || !$dateTo) {
            return response()->json(['message' => 'date_from and date_to are required'], 422);
        }

        if ($this->exceedsMaxRange($dateFrom, $dateTo)) {
            return $this->maxRangeResponse();
        }

        $filters = [
            'date_from' => Carbon::parse($dateFrom)->format('Y-m-d'),
            'date_to' => Carbon::parse($dateTo)->format('Y-m-d'),
            'payment_method' => $request->input('payment_method'),
            'owner_user_id' => $request->filled('owner_user_id') ? (int) $request->input('owner_user_id') : null,
            'zone_id' => $request->filled('zone_id') ? (int) $request->input('zone_id') : null,
            'customer_id' => $request->filled('customer_id') ? (int) $request->input('customer_id') : null,
            'collection_status' => $request->input('collection_status'),
            'search' => $request->input('search'),
        ];

        return response()->json($this->service->dashboard($filters));
    }

    public function products(Request $request): JsonResponse
    {
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        if (!$dateFrom || !$dateTo) {
            return response()->json(['message' => 'date_from and date_to are required'], 422);
        }

        if ($this->exceedsMaxRange($dateFrom, $dateTo)) {
            return $this->maxRangeResponse();
        }

        $filters = [
            'date_from' => Carbon::parse($dateFrom)->format('Y-m-d'),
            'date_to' => Carbon::parse($dateTo)->format('Y-m-d'),
            'zone_id' => $request->filled('zone_id') ? (int) $request->input('zone_id') : null,
            'owner_user_id' => $request->filled('owner_user_id') ? (int) $request->input('owner_user_id') : null,
            'customer_id' => $request->filled('customer_id') ? (int) $request->input('customer_id') : null,
            'category_id' => $request->filled('category_id') ? (int) $request->input('category_id') : null,
            'product_id' => $request->filled('product_id') ? (int) $request->input('product_id') : null,
            'min_quantity' => $request->input('min_quantity'),
            'max_quantity' => $request->input('max_quantity'),
        ];

        return response()->json($this->service->productsBreakdown($filters));
    }

    /**
     * GET finance/expenses: totales de gastos del rango por scope, categoría, mes y medio de pago.
     * Mismos parámetros de rango que finance/dashboard (date_from, date_to). Permisos: los del
     * controller (roles 1, 2, 4), que son los de ExpensePolicy::viewAny. Sin `data` envoltorio.
     */
    public function expenses(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date_from' => 'required|date_format:Y-m-d',
            'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
            'delivery_id' => 'nullable|integer',
            'scope' => 'nullable|in:all,general,delivery',
        ]);

        if ($this->exceedsMaxRange($data['date_from'], $data['date_to'])) {
            return $this->maxRangeResponse();
        }

        $summary = Expense::summary([
            'date_from' => $data['date_from'],
            'date_to' => $data['date_to'],
            'delivery_id' => isset($data['delivery_id']) ? (int) $data['delivery_id'] : null,
            'scope' => $data['scope'] ?? 'all',
        ]);

        return response()->json(array_merge([
            'meta' => [
                'date_from' => $data['date_from'],
                'date_to' => $data['date_to'],
            ],
        ], $summary));
    }

    /**
     * Tope de rango: 366 días inclusive (un año completo, también bisiesto).
     * Con date_from > date_to la diferencia es negativa y no se bloquea (comportamiento previo).
     */
    private function exceedsMaxRange(string $dateFrom, string $dateTo): bool
    {
        return Carbon::parse($dateFrom)->startOfDay()->diffInDays(Carbon::parse($dateTo)->startOfDay(), false) >= self::MAX_RANGE_DAYS;
    }

    private function maxRangeResponse(): JsonResponse
    {
        return response()->json(['message' => 'date range cannot exceed ' . self::MAX_RANGE_DAYS . ' days'], 422);
    }
}
