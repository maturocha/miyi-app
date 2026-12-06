<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ProfitabilityReportService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reportes con costos: solo admin (1) y administración (4), los roles que ven
 * price_purchase (ver ProductResource).
 */
class ReportsController extends Controller
{
    const MAX_RANGE_DAYS = 366;

    /** @var ProfitabilityReportService */
    protected $service;

    public function __construct(ProfitabilityReportService $service)
    {
        $this->middleware(function ($request, $next) {
            abort_unless(in_array((int) optional($request->user())->role_id, [1, 4], true), 403);
            return $next($request);
        });
        $this->service = $service;
    }

    /**
     * GET /reports/profitability?from=Y-m-d&to=Y-m-d[&id_product=][&id_category=]
     */
    public function profitability(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'id_product' => 'nullable|integer',
            'id_category' => 'nullable|integer',
        ]);

        // Mismo tope que el dashboard de finanzas: 366 días inclusive.
        if (Carbon::parse($data['from'])->diffInDays(Carbon::parse($data['to'])) >= self::MAX_RANGE_DAYS) {
            return response()->json([
                'message' => 'El rango no puede superar ' . self::MAX_RANGE_DAYS . ' días.',
                'errors' => ['to' => ['El rango no puede superar ' . self::MAX_RANGE_DAYS . ' días.']],
            ], 422);
        }

        return response()->json($this->service->report([
            'from' => $data['from'],
            'to' => $data['to'],
            'id_product' => isset($data['id_product']) ? (int) $data['id_product'] : null,
            'id_category' => isset($data['id_category']) ? (int) $data['id_category'] : null,
        ]));
    }
}
