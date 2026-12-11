<?php

namespace App\Http\Requests;

use App\Models\Delivery;
use App\Models\Enums\ExpenseCategory;
use App\Models\Enums\PaymentMethod;
use App\Models\Expense;
use Illuminate\Foundation\Http\FormRequest;

class UpdateExpenseRequest extends FormRequest
{
    /**
     * Editar el gasto actual; y si cambia de reparto (o pasa a general), también
     * poder crear gastos en el reparto de destino.
     */
    public function authorize()
    {
        $user = $this->user();
        $expense = $this->route('expense');

        if (!$user->can('update', $expense)) {
            return false;
        }

        if (!$this->has('delivery_id')) {
            return true;
        }

        $target = $this->deliveryFromInput();
        $targetId = $target ? (int) $target->id : null;
        $currentId = $expense->delivery_id ? (int) $expense->delivery_id : null;

        if ($targetId === $currentId) {
            return true;
        }

        return $user->can('create', [Expense::class, $target]);
    }

    public function rules()
    {
        return [
            'date' => 'sometimes|date_format:Y-m-d',
            'amount' => 'sometimes|numeric|gt:0|max:99999999.99',
            'category' => 'sometimes|in:' . implode(',', ExpenseCategory::all()),
            'payment_method' => 'sometimes|in:' . implode(',', PaymentMethod::all()),
            'notes' => 'nullable|string|max:2000',
            'delivery_id' => 'sometimes|nullable|integer|exists:deliveries,id',
        ];
    }

    /**
     * Reparto indicado en delivery_id (null si no hay, es general o no existe).
     */
    public function deliveryFromInput(): ?Delivery
    {
        $id = $this->input('delivery_id');

        return ($id !== null && is_numeric($id)) ? Delivery::find((int) $id) : null;
    }
}
