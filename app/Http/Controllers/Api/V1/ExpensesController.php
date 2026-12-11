<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExpenseRequest;
use App\Http\Requests\UpdateExpenseRequest;
use App\Http\Resources\ExpenseResource;
use App\Models\Enums\ExpenseCategory;
use App\Models\Enums\PaymentMethod;
use App\Models\Expense;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ExpensesController extends Controller
{
    /**
     * GET /expenses — listado paginado con filtros. `meta.total_amount` es la suma
     * del filtro completo (no solo de la página).
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Expense::class);

        $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'category' => 'nullable|in:' . implode(',', ExpenseCategory::all()),
            'payment_method' => 'nullable|in:' . implode(',', PaymentMethod::all()),
            'delivery_id' => 'nullable|integer',
            'scope' => 'nullable|in:all,general,delivery',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $filtered = $this->filteredQuery($request);
        $totalAmount = round((float) (clone $filtered)->sum('amount'), 2);

        $perPage = min(max((int) ($request->input('per_page') ?? 20), 1), 100);
        $paginator = $filtered
            ->with(['delivery:id,delivery_date', 'user:id,name'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => ExpenseResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'total_amount' => $totalAmount,
            ],
        ]);
    }

    /**
     * GET /expense-categories — keys fijas y su label.
     */
    public function categories(): JsonResponse
    {
        $rows = [];
        foreach (ExpenseCategory::labels() as $key => $label) {
            $rows[] = ['key' => $key, 'label' => $label];
        }

        return response()->json(['data' => $rows]);
    }

    public function store(StoreExpenseRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['user_id'] = Auth::id();

        $expense = Expense::create($data);

        return (new ExpenseResource($this->withRelations($expense)))->response()->setStatusCode(201);
    }

    public function update(UpdateExpenseRequest $request, Expense $expense): JsonResponse
    {
        $expense->update($request->validated());

        return (new ExpenseResource($this->withRelations($expense->fresh())))->response()->setStatusCode(200);
    }

    public function destroy(Expense $expense): JsonResponse
    {
        $this->authorize('delete', $expense);

        $expense->delete();

        return response()->json(null, 204);
    }

    /**
     * Query con los filtros del listado (sin orden ni paginado).
     */
    protected function filteredQuery(Request $request): Builder
    {
        return Expense::query()
            ->when($request->filled('from'), function (Builder $q) use ($request) {
                $q->where('date', '>=', $request->input('from'));
            })
            ->when($request->filled('to'), function (Builder $q) use ($request) {
                $q->where('date', '<=', $request->input('to'));
            })
            ->when($request->filled('category'), function (Builder $q) use ($request) {
                $q->where('category', $request->input('category'));
            })
            ->when($request->filled('payment_method'), function (Builder $q) use ($request) {
                $q->where('payment_method', $request->input('payment_method'));
            })
            ->when($request->filled('delivery_id'), function (Builder $q) use ($request) {
                $q->where('delivery_id', (int) $request->input('delivery_id'));
            })
            ->when($request->input('scope') === 'general', function (Builder $q) {
                $q->whereNull('delivery_id');
            })
            ->when($request->input('scope') === 'delivery', function (Builder $q) {
                $q->whereNotNull('delivery_id');
            });
    }

    protected function withRelations(Expense $expense): Expense
    {
        return $expense->load(['delivery:id,delivery_date', 'user:id,name']);
    }
}
