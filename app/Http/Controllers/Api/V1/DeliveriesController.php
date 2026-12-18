<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\AccountEntrySourceHelper;
use App\Models\AccountEntry;
use App\Models\Delivery;
use App\Models\Enums\AccountEntryType;
use App\Models\Enums\DeliveryOrderStatus;
use App\Models\Enums\DeliveryStatus;
use App\Models\Order;
use App\Services\DeliveryService;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeliveryStoreRequest;
use App\Http\Requests\DeliveryUpdateRequest;
use App\Http\Requests\DeliveryAddOrderRequest;
use App\Http\Requests\DeliveryOrderUpdateRequest;
use App\Http\Resources\AccountEntryResource;
use App\Http\Resources\DeliveryOrderResource;
use App\Http\Resources\DeliveryResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class DeliveriesController extends Controller
{
    /** Roles que ven el detalle de cualquier reparto: admin (1) y Administración (4). Los demás, solo si son dueños. */
    const DETAIL_ROLES = [1, 4];

    protected $deliveryService;

    /**
     * Detalle, cobros y cargas de un reparto (y `totals` del POST de cobro): admin /
     * Administración, o el dueño. Ids comparados como int (la DB puede traer strings).
     */
    public static function canViewDetail($user, Delivery $delivery): bool
    {
        if (!$user) {
            return false;
        }
        if (in_array((int) $user->role_id, self::DETAIL_ROLES, true)) {
            return true;
        }
        return $delivery->owner_user_id !== null && (int) $delivery->owner_user_id === (int) $user->id;
    }

    public function __construct(DeliveryService $deliveryService)
    {
        $this->deliveryService = $deliveryService;
    }

    /**
     * Display a listing of deliveries.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->paginatedQuery($request));
    }

    /**
     * Store a newly created delivery.
     *
     * @param DeliveryStoreRequest $request
     * @return JsonResponse
     */
    public function store(DeliveryStoreRequest $request): JsonResponse
    {
        // Check authorization: only admin (role_id = 1) or administración (role_id = 3) can create
        $this->authorize('create', Delivery::class);
        
        $delivery = $this->deliveryService->createDelivery($request->validated());

        return (new DeliveryResource($delivery))->response()->setStatusCode(201);
    }

    /**
     * Display the specified delivery.
     *
     * @param Request $request
     * @param int $id
     * @return JsonResponse
     */
    public function show(Request $request, $id): JsonResponse
    {
        $delivery = Delivery::with([
            'owner:id,name',
            'deliveryOrders.payments',
            'deliveryOrders.order:id,date,total,id_customer',
            'deliveryOrders.order.customer:id,name,address,cellphone,current_balance,id_neighborhood',
            'deliveryOrders.order.customer.neighborhood:id,name,id_zone',
            'deliveryOrders.order.customer.neighborhood.zone:id,name',
        ])->find($id);

        if (!$delivery) {
            return response()->json(['data' => 'Resource not found'], 404);
        }

        // Check permissions: admin / administración, o el dueño del reparto
        $user = Auth::user();
        if (!self::canViewDetail($user, $delivery)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $deliveryOrderIds = $delivery->deliveryOrders->pluck('id');
        $accountEntries = AccountEntry::query()
            ->with(['customer:id,name', 'createdByUser:id,name', 'paymentMethods'])
            ->where(function ($q) use ($delivery, $deliveryOrderIds) {
                $q->where(function ($q2) use ($delivery) {
                    $q2->where('source_type', 'delivery')->where('source_id', $delivery->id);
                })->orWhere(function ($q2) use ($deliveryOrderIds) {
                    $q2->where('source_type', 'delivery_orders')->whereIn('source_id', $deliveryOrderIds);
                });
            })
            ->orderByDesc('occurred_at')
            ->get();
        $delivery->setRelation('accountEntries', $accountEntries);
        $delivery->load(['expenses.user:id,name']);
        // Los gastos son de este reparto: sin query extra por gasto.
        $delivery->expenses->each->setRelation('delivery', $delivery);
        // Todos los asientos son de este reparto: contexto sin queries extra (N+1).
        AccountEntrySourceHelper::rememberDelivery($delivery, $deliveryOrderIds);
        $this->attachPreviousBalances($delivery);

        return (new DeliveryResource($delivery))->response()->setStatusCode(200);
    }

    /**
     * Setea `previous_balance` en el cliente de cada order del reparto (ver Delivery::previousBalancesByCustomer).
     *
     * @param Delivery $delivery
     * @return void
     */
    private function attachPreviousBalances(Delivery $delivery): void
    {
        $balances = $delivery->previousBalancesByCustomer();

        foreach ($delivery->deliveryOrders as $deliveryOrder) {
            $customer = $deliveryOrder->order ? $deliveryOrder->order->customer : null;
            if ($customer) {
                $customer->setAttribute('previous_balance', $balances[(int) $customer->id] ?? 0.0);
            }
        }
    }

    /**
     * List account entries (cobros) for this delivery: source_type=delivery + source_id, or source_type=delivery_orders + source_id in delivery's delivery_orders.
     *
     * @param Request $request
     * @param Delivery $delivery
     * @return JsonResponse
     */
    public function accountEntries(Request $request, Delivery $delivery): JsonResponse
    {
        $user = Auth::user();
        if (!self::canViewDetail($user, $delivery)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $deliveryOrderIds = $delivery->deliveryOrders()->pluck('id');

        $entries = AccountEntry::query()
            ->with(['customer:id,name', 'createdByUser:id,name', 'paymentMethods'])
            ->where(function ($q) use ($delivery, $deliveryOrderIds) {
                $q->where(function ($q2) use ($delivery) {
                    $q2->where('source_type', 'delivery')->where('source_id', $delivery->id);
                })->orWhere(function ($q2) use ($deliveryOrderIds) {
                    $q2->where('source_type', 'delivery_orders')->whereIn('source_id', $deliveryOrderIds);
                });
            })
            ->orderByDesc('occurred_at')
            ->get();
        AccountEntrySourceHelper::preload($entries);

        return response()->json(['data' => AccountEntryResource::collection($entries)]);
    }

    /**
     * Get loading list (cargas) for the delivery: products and quantities by category.
     *
     * @param Delivery $delivery
     * @return JsonResponse
     */
    public function cargas(Delivery $delivery): JsonResponse
    {
        if ($delivery->status === DeliveryStatus::CLOSED) {
            return response()->json(['message' => 'Reparto cerrado'], 404);
        }

        $user = Auth::user();
        if (!self::canViewDetail($user, $delivery)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $details = Order::getProductsByDelivery($delivery->id);
        $detailsArray = $details->map(function ($row) {
            return [
                'zone' => $row->zone,
                'category' => $row->category,
                'name' => $row->name,
                'cant' => (int) $row->cant,
            ];
        })->values()->toArray();

        return response()->json([
            'data' => [
                'delivery_date' => $delivery->delivery_date ? $delivery->delivery_date->format('Y-m-d') : '',
                'details' => $detailsArray,
            ],
        ]);
    }

    /**
     * Update the specified delivery.
     *
     * @param DeliveryUpdateRequest $request
     * @param Delivery $delivery
     * @return JsonResponse
     */
    public function update(DeliveryUpdateRequest $request, Delivery $delivery): JsonResponse
    {
        // Check authorization
        $this->authorize('update', $delivery);
        
        $validated = $request->validated();

        $ordersPayload = $validated['orders'] ?? null;

        // Don't allow updating status directly through update endpoint
        unset($validated['status'], $validated['orders']);

        try {
            // Datos del reparto + pedidos en una sola transacción: si el sync
            // falla (ej. pedido asignado a otro reparto) no queda a medias.
            DB::transaction(function () use ($delivery, $validated, $ordersPayload) {
                $delivery->update($validated);

                if (is_array($ordersPayload)) {
                    $this->deliveryService->syncOrders($delivery, $ordersPayload);
                }
            });
        } catch (\Illuminate\Database\QueryException $e) {
            // Error de DB: 500 normal, sin exponer el SQL como mensaje de negocio.
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return (new DeliveryResource($delivery->fresh()))->response()->setStatusCode(200);
    }

    /**
     * Remove the specified delivery.
     *
     * @param Request $request
     * @param Delivery $delivery
     * @return JsonResponse
     */
    public function destroy(Request $request, Delivery $delivery): JsonResponse
    {
        $this->authorize('delete', $delivery);
        
        if ($delivery->status === DeliveryStatus::CLOSED) {
            return response()->json([
                'success' => false,
                'message' => 'No se puede eliminar un reparto cerrado.',
            ], 422);
        }

        try {
            $delivery->delete();

            return response()->json($this->paginatedQuery($request));
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Add pending orders from the zone to the delivery.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function addPendingOrders(Request $request, $id): JsonResponse
    {
        $delivery = Delivery::findOrFail($id);
        $this->authorize('addOrders', $delivery);

        $zoneId = (int) $request->input('zone_id');
        $date = $request->input('date', $delivery->delivery_date ? $delivery->delivery_date->format('Y-m-d') : null);
        if (!$zoneId || !$date) {
            return response()->json(['message' => 'zone_id y date son requeridos'], 422);
        }

        $added = $this->deliveryService->addPendingOrders($delivery, $zoneId, $date);

        return response()->json([
            'success' => true,
            'message' => "Se agregaron {$added} pedidos pendientes.",
            'added' => $added,
        ]);
    }

    /**
     * Add a single order to the delivery.
     *
     * @param DeliveryAddOrderRequest $request
     * @param int $id
     * @return JsonResponse
     */
    public function addOrder(DeliveryAddOrderRequest $request, $id): JsonResponse
    {
        $delivery = Delivery::findOrFail($id);
        $validated = $request->validated();
        $order = Order::findOrFail($validated['order_id']);

        try {
            $this->deliveryService->addOrder(
                $delivery,
                $order,
                $validated['override'] ?? false
            );

            return response()->json([
                'success' => true,
                'message' => 'Pedido agregado al reparto correctamente.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Update a delivery order (pivot).
     *
     * @param DeliveryOrderUpdateRequest $request
     * @param int $id
     * @param int $orderId
     * @return JsonResponse
     */
    public function updateOrder(DeliveryOrderUpdateRequest $request, $id, $orderId): JsonResponse
    {
        $delivery = Delivery::findOrFail($id);
        $order = Order::findOrFail($orderId);

        // Verify order belongs to delivery
        if (!$delivery->orders()->where('orders.id', $orderId)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'El pedido no pertenece a este reparto.',
            ], 404);
        }

        try {
            $this->deliveryService->updateDeliveryOrder($delivery, $order, $request->validated());
        } catch (\DomainException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $fresh = $this->deliveryService->loadForOperationResponse((int) $delivery->id);

        return response()->json([
            'success' => true,
            'message' => 'Pedido actualizado correctamente.',
            // Mismo elemento que `data.orders[]` y mismos `data.totals` de GET /deliveries/{id}.
            'delivery_order' => $this->deliveryOrderPayload($fresh, (int) $order->id),
            'totals' => (new DeliveryResource($fresh))->totals(),
        ]);
    }

    /**
     * PUT /deliveries/{id}/expenses: retirado. Los gastos viven en la tabla expenses;
     * usar POST/PUT/DELETE /expenses. Se responde 410 en vez de escribir la columna
     * legacy, que ya no es la fuente del neto.
     *
     * @param Request $request
     * @param int $id
     * @return JsonResponse
     */
    public function updateExpenses(Request $request, $id): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Endpoint retirado: registrá los gastos con POST/PUT/DELETE /expenses (delivery_id = reparto).',
        ], 410);
    }

    /**
     * Elemento de `orders` del show (DeliveryOrderResource con order.customer.neighborhood.zone
     * y payments) para un pedido del reparto ya releído.
     *
     * @param Delivery $delivery con deliveryOrders.payments y deliveryOrders.order cargados
     * @param int $orderId
     * @return array|null
     */
    protected function deliveryOrderPayload(Delivery $delivery, int $orderId): ?array
    {
        $deliveryOrder = $delivery->deliveryOrders->first(function ($row) use ($orderId) {
            return (int) $row->order_id === $orderId;
        });
        if (!$deliveryOrder) {
            return null;
        }

        if ($deliveryOrder->order) {
            $deliveryOrder->order->load([
                'customer:id,name,address,cellphone,current_balance,id_neighborhood',
                'customer.neighborhood:id,name,id_zone',
                'customer.neighborhood.zone:id,name',
            ]);
        }

        return (new DeliveryOrderResource($deliveryOrder))->resolve();
    }

    /**
     * Start the delivery.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function start($id): JsonResponse
    {
        $delivery = Delivery::findOrFail($id);
        $this->authorize('start', $delivery);

        try {
            $this->deliveryService->startDelivery($delivery);

            return response()->json([
                'success' => true,
                'message' => 'Reparto iniciado correctamente.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Finish the delivery.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function finish($id): JsonResponse
    {
        $delivery = Delivery::findOrFail($id);
        $this->authorize('finish', $delivery);

        try {
            $this->deliveryService->finishDelivery($delivery);

            return response()->json([
                'success' => true,
                'message' => 'Reparto finalizado correctamente.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Close the delivery.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function close($id): JsonResponse
    {
        $delivery = Delivery::findOrFail($id);
        $this->authorize('close', $delivery);

        try {
            $this->deliveryService->closeDelivery($delivery);

            return response()->json([
                'success' => true,
                'message' => 'Reparto cerrado correctamente.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Get the paginated resource query.
     *
     * @param Request $request
     * @return LengthAwarePaginator
     */
    protected function paginatedQuery(Request $request): LengthAwarePaginator
    {
        $user = Auth::user();

        // Misma fórmula que el detalle (Delivery::collectedByPaymentMethod):
        // líneas de pago + fallback legacy (sin líneas, con método) + cobros extra
        // del reparto. Antes el listado sumaba solo collected_amount y no incluía
        // los cobros fuera del reparto.
        $collectedSql = '('
            . '(SELECT COALESCE(SUM(dop.amount), 0) FROM delivery_order_payments dop'
            . ' JOIN delivery_orders d ON d.id = dop.delivery_order_id'
            . ' WHERE d.delivery_id = deliveries.id AND dop.amount > 0)'
            . ' + (SELECT COALESCE(SUM(d.collected_amount), 0) FROM delivery_orders d'
            . ' WHERE d.delivery_id = deliveries.id AND d.payment_method IS NOT NULL'
            . " AND d.payment_method <> '' AND d.collected_amount > 0"
            . ' AND NOT EXISTS (SELECT 1 FROM delivery_order_payments dop2 WHERE dop2.delivery_order_id = d.id))'
            . ' + (SELECT COALESCE(SUM(apm.amount), 0) FROM account_entry_payment_methods apm'
            . ' JOIN account_entries ae ON ae.id = apm.account_entry_id'
            . " WHERE ae.source_type = 'delivery' AND ae.source_id = deliveries.id"
            . ' AND ae.type = ? AND apm.amount > 0)'
            . ') as collected_total';

        // Gastos del reparto (tabla expenses), sumados en la misma query del listado.
        $expensesSubquery = DB::table('expenses')
            ->selectRaw('COALESCE(SUM(expenses.amount), 0)')
            ->whereColumn('expenses.delivery_id', 'deliveries.id');

        $salesSubquery = DB::table('delivery_orders')
            ->join('orders', 'delivery_orders.order_id', '=', 'orders.id')
            ->selectRaw('COALESCE(SUM(orders.total), 0)')
            ->whereColumn('delivery_orders.delivery_id', 'deliveries.id');

        $deliveries = Delivery::with(['owner:id,name'])
            ->withCount([
                'orders',
                // Pedidos entregados (misma fuente que el resumen de Operar Reparto:
                // delivery_orders.delivery_status = delivered). Campo aditivo para el listado mobile.
                'orders as delivered_orders_count' => function ($query) {
                    $query->where('delivery_orders.delivery_status', DeliveryOrderStatus::DELIVERED);
                },
            ])
            ->addSelect([
                'orders_sales_total' => $salesSubquery,
                'expenses_total' => $expensesSubquery,
            ])
            ->selectRaw($collectedSql, [AccountEntryType::PAYMENT])
            ->when(!in_array($user->role_id, [1, 4]), function ($query) use ($user) {
                // Repartidores solo ven sus propios repartos
                $query->where('owner_user_id', $user->id);
            })
            ->when($request->has('date_from'), function ($query) use ($request) {
                $query->where('delivery_date', '>=', $request->input('date_from'));
            })
            ->when($request->has('date_to'), function ($query) use ($request) {
                $query->where('delivery_date', '<=', $request->input('date_to'));
            })
            ->when($request->has('status'), function ($query) use ($request) {
                $query->where('status', $request->input('status'));
            })
            ->when($request->has('owner_user_id'), function ($query) use ($request) {
                $query->where('owner_user_id', $request->input('owner_user_id'));
            })
            ->when($request->has('search'), function ($query) use ($request) {
                $search = trim((string) $request->input('search'));
                if ($search != '') {
                    $query->where('id', $search);
                }
            })
            ->orderBy('delivery_date', $this->sortDirection($request, 'DESC'))
            ->orderBy('id', $this->sortDirection($request, 'DESC'));

        return $deliveries->paginate($this->perPage($request, 40, 100));
    }
}
