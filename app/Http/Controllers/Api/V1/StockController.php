<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Stock;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Http\Requests\StockFormRequest;
use App\Services\StockEntryService;

class StockController extends Controller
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
     * Store a new resource.
     *
     * @param Illuminate\Http\Request $request
     *
     * @return Illuminate\Http\JsonResponse
     */
    public function store(StockFormRequest $request, StockEntryService $stockEntries) : JsonResponse
    {
        $stock = $stockEntries->register($request->validated(), \Auth::id());

        return response()->json($stock, 201);
    }

    /**
     * Show a resource.
     *
     * @param Illuminate\Http\Request $request
     * @param App\Order $order
     *
     * @return Illuminate\Http\JsonResponse
     */
    public function show($id) : JsonResponse

    {
        $order = Stock::getByID($id);
        if ($order) {
            $order['details'] = Stock::getDetailsByID($id);
            $response['data'] = $order;
            $response = response()->json($response, 200);
        } else {
            $response = response()->json(['data' => 'Resource not found'], 404);
        }
        
        return $response;

    }

    /**
     * Editar/borrar movimientos no está soportado por la API: para corregir un
     * movimiento se carga uno inverso, así queda el historial. (Si algún camino
     * Eloquent borra o edita una línea, Stock_details revierte su stock.) Antes
     * estos métodos usaban `Order` sin importar y daban 500 siempre.
     */
    public function update(Request $request, $id) : JsonResponse
    {
        return response()->json([
            'message' => 'No se puede editar un movimiento de stock. Cargá un movimiento inverso.',
        ], 405);
    }

    public function destroy(Request $request, $id) : JsonResponse
    {
        return response()->json([
            'message' => 'No se puede eliminar un movimiento de stock. Cargá un movimiento inverso.',
        ], 405);
    }

    /**
     * Restore a resource.
     *
     * @param Illuminate\Http\Request $request
     * @param string $id
     *
     * @return Illuminate\Http\JsonResponse
     */
    public function restore(Request $request, $id)
    {
        $order = Order::withTrashed()->where('id', $id)->first();
        $order->deleted_at = null;
        $order->update();

        return response()->json($this->paginatedQuery($request));
    }


    /**
     * Get the paginated resource query.
     *
     * @param Illuminate\Http\Request
     *
     * @return Illuminate\Pagination\LengthAwarePaginator
     */
    protected function paginatedQuery(Request $request) : LengthAwarePaginator
    {
        $query = Stock::getAll();
        $type = $request->input('type', null);

        if (!is_null($type)) {
            $this->filter($query, 'type', ['=' => $type]);
        }

        $page = $query->orderBy('stocks.id', 'DESC')->paginate($this->perPage($request, 40, 100));

        // F2-10: `details` (group_concat de productos) solo para la página.
        $details = Stock::getDetailsNamesByIds($page->getCollection()->pluck('id')->all());
        $page->getCollection()->each(function ($stock) use ($details) {
            $stock->setAttribute('details', $details->get($stock->id));
        });

        return $page;
    }

    /**
     * Filter a specific column property
     *
     * @param mixed $orders
     * @param string $property
     * @param array $filters
     *
     * @return void
     */
    protected function filter($orders, string $property, array $filters)
    {
        foreach ($filters as $keyword => $value) {
            // Needed since LIKE statements requires values to be wrapped by %
            if (in_array($keyword, ['like', 'nlike'])) {
                $orders->where(
                    $property,
                    _to_sql_operator($keyword),
                    "%{$value}%"
                );

                return;
            }

            $orders->where($property, _to_sql_operator($keyword), "{$value}");
        }
    }
}
