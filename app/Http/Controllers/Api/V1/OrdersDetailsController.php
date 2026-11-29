<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Order;
use App\Models\Order_details;
use App\Models\Promotion;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Http\Requests\OrderDetailsStoreRequest;
use App\Http\Requests\OrderDetailsUpdateRequest;
use App\Http\Resources\OrderDetailsResource;

class OrdersDetailsController extends Controller
{
    /**
     * List all resource.
     *
     * @param Illuminate\Http\Request $request
     *
     * @return Illuminate\Http\JsonResponse
     */
    public function index(Request $request) : JsonResponse
    {
        return response()->json($this->paginatedQuery($request));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param App\Http\Requests\OrderDetailsStoreRequest $request
     * @return Illuminate\Http\JsonResponse
     */
    public function store(OrderDetailsStoreRequest $request) : JsonResponse
    {
        $data = $request->validated();

        try {
            // Pedido entregado en reparto cerrado: no se modifican sus líneas.
            $orderDetail = DB::transaction(function () use ($data) {
                Order::lockForEdit((int) $data['id_order']);
                $orderDetail = Order_details::create($data);
                $this->updateOrderTotal($orderDetail->id_order);
                return $orderDetail;
            });
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        // Cargar relaciones si se solicita
        if ($request->has('with_promotion') && $request->with_promotion == '1') {
            $orderDetail->load('promotion:id,name,type');
        }

        $orderDetail->loadMissing('product.category:id,name');

        return response()->json(new OrderDetailsResource($orderDetail), 201);
    }

    /**
     * Show a resource.
     *
     * @param Illuminate\Http\Request $request
     * @param App\Order_details $orderDetail
     *
     * @return Illuminate\Http\JsonResponse
     */
    public function show(Request $request, Order_details $orderDetail) : JsonResponse
    {
        // Cargar relaciones si se solicita
        if ($request->has('with_promotion') && $request->with_promotion == '1') {
            $orderDetail->load('promotion:id,name,type');
        }

        $orderDetail->loadMissing('product.category:id,name');

        return response()->json(new OrderDetailsResource($orderDetail));
    }

    /**
     * Update a resource.
     *
     * @param App\Http\Requests\OrderDetailsUpdateRequest $request
     * @param App\Order_details $detail
     *
     * @return Illuminate\Http\JsonResponse
     */
    public function update(OrderDetailsUpdateRequest $request, Order_details $detail) : JsonResponse
    {
        $data = $request->validated();

        try {
            DB::transaction(function () use ($detail, $data) {
                Order::lockForEdit((int) $detail->id_order);
                $detail->fill($data);
                $detail->update();
                $this->updateOrderTotal($detail->id_order);
            });
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        // Cargar relaciones si se solicita
        if ($request->has('with_promotion') && $request->with_promotion == '1') {
            $detail->load('promotion:id,name,type');
        }

        $detail->loadMissing('product.category:id,name');

        return response()->json(new OrderDetailsResource($detail));
    }

    /**
     * Destroy a resource.
     *
     * @param Illuminate\Http\Request $request
     * @param App\Order_details $detail
     *
     * @return Illuminate\Http\JsonResponse
     */
    public function destroy(Request $request, Order_details $detail) : JsonResponse
    {
        try {
            DB::transaction(function () use ($detail) {
                $orderId = (int) $detail->id_order;
                Order::lockForEdit($orderId);
                $detail->delete();

                // Actualizar el total de la orden después de eliminar el detalle
                $this->updateOrderTotal($orderId);
            });

            return response()->json([
                'success' => true,
                'message' => 'Detalle del pedido eliminado exitosamente'
            ]);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al eliminar el detalle del pedido: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get the paginated resource query.
     *
     * @param Illuminate\Http\Request $request
     *
     * @return Illuminate\Pagination\LengthAwarePaginator
     */
    protected function paginatedQuery(Request $request) : LengthAwarePaginator
    {
        $sortColumns = [
            'id' => 'order_details.id',
            'id_order' => 'order_details.id_order',
            'id_product' => 'order_details.id_product',
            'quantity' => 'order_details.quantity',
            'discount' => 'order_details.discount',
            'weight' => 'order_details.weight',
            'price_unit' => 'order_details.price_unit',
            'price_final' => 'order_details.price_final',
            'created_at' => 'order_details.created_at',
            'updated_at' => 'order_details.updated_at',
        ];

        $orderDetails = Order_details::query()
        ->when($request->has('search'), function ($query) use ($request) {
            $search = $request->input('search');
            return $query->whereHas('product', function ($q) use ($search) {
                $q->where('name', 'like', "%$search%");
            });
        })
        ->when($request->has('id_order'), function ($query) use ($request) {
            return $query->where('order_details.id_order', $request->id_order);
        })
        ->when($request->has('id_product'), function ($query) use ($request) {
            return $query->where('order_details.id_product', $request->id_product);
        })
        ->when($request->has('promotion_id'), function ($query) use ($request) {
            return $query->where('order_details.promotion_id', $request->promotion_id);
        })
        ->when($request->has('with_promotion') && $request->with_promotion == '1', function ($query) {
            return $query->with('promotion:id,name,type');
        })
        ->with(['product:id,name,code_miyi,id_category', 'product.category:id,name']);

        // Líneas de un pedido sin orden explícito: mismo orden que el detalle
        // del pedido (categoría, nombre, id). Con sortBy válido se respeta.
        $sortBy = $request->input('sortBy');
        if ($request->has('id_order') && !(is_string($sortBy) && isset($sortColumns[$sortBy]))) {
            $orderDetails->sortedByCategoryAndName();
        } else {
            $orderDetails->orderBy(
                $this->sortColumn($request, $sortColumns, 'order_details.created_at'),
                $this->sortDirection($request, 'DESC')
            );
        }

        return $orderDetails->paginate($this->perPage($request, 40, 100));
    }

    /**
     * Calculate and update the order total based on its details.
     *
     * @param int $orderId
     * @return void
     */
    protected function updateOrderTotal(int $orderId): void
    {
        $order = Order::find($orderId);
        
        if (!$order) {
            return;
        }

        $order->recalculateTotals();
    }
}
