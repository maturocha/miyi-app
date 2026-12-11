<?php

namespace App\Http\Requests;

use App\Models\Delivery;
use App\Models\Enums\ExpenseCategory;
use App\Models\Enums\PaymentMethod;
use App\Models\Expense;
use Illuminate\Foundation\Http\FormRequest;

class StoreExpenseRequest extends FormRequest
{
    public function authorize()
    {
        return $this->user()->can('create', [Expense::class, $this->deliveryFromInput()]);
    }

    public function rules()
    {
        return [
            'date' => 'required|date_format:Y-m-d',
            'amount' => 'required|numeric|gt:0|max:99999999.99',
            'category' => 'required|in:' . implode(',', ExpenseCategory::all()),
            'payment_method' => 'required|in:' . implode(',', PaymentMethod::all()),
            'notes' => 'nullable|string|max:2000',
            'delivery_id' => 'nullable|integer|exists:deliveries,id',
        ];
    }

    /**
     * Reparto indicado en delivery_id (o null si no hay o no existe; la validación
     * de exists devuelve el 422 correspondiente).
     */
    public function deliveryFromInput(): ?Delivery
    {
        $id = $this->input('delivery_id');

        return ($id !== null && is_numeric($id)) ? Delivery::find((int) $id) : null;
    }
}
