<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Services\ExpenseAnalyticsService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /analytics/expenses: totales de gastos por categoría, mes, medio de pago y scope.
 * Permisos: los mismos que el listado de gastos (ExpensePolicy::viewAny, roles 1, 2, 4),
 * que es el criterio del tab de Analytics.
 */
class ExpenseAnalyticsController extends Controller
{
    const MAX_RANGE_DAYS = 366;

    /** @var ExpenseAnalyticsService */
    protected $service;

    public function __construct(ExpenseAnalyticsService $service)
    {
        $this->service = $service;
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Expense::class);

        $data = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'delivery_id' => 'nullable|integer',
            'scope' => 'nullable|in:all,general,delivery',
        ]);

        // Mismo tope que el resto de analytics: 366 días inclusive.
        if (Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) >= self::MAX_RANGE_DAYS) {
            return response()->json([
                'message' => 'El rango no puede superar ' . self::MAX_RANGE_DAYS . ' días.',
                'errors' => ['to' => ['El rango no puede superar ' . self::MAX_RANGE_DAYS . ' días.']],
            ], 422);
        }

        return response()->json($this->service->report([
            'from' => $data['from'],
            'to' => $data['to'],
            'delivery_id' => isset($data['delivery_id']) ? (int) $data['delivery_id'] : null,
            'scope' => $data['scope'] ?? 'all',
        ]));
    }
}
