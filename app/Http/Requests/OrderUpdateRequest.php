<?php

namespace App\Http\Requests;

use App\Models\Enums\OrderStatus;
use Illuminate\Foundation\Http\FormRequest;

class OrderUpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'id_customer' => 'sometimes|exists:customers,id',
            'status' => 'sometimes|in:' . implode(',', OrderStatus::all()),
            'notes' => 'nullable|string|max:1000',
            'delivery_cost' => 'nullable|numeric|min:0|max:999999.99',
            'discount' => 'nullable|numeric|min:0|max:100',
            'date' => 'nullable|date_format:Y-m-d',
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array
     */
    public function messages()
    {
        return [
            'notes.string' => 'Las notas deben ser texto.',
            'notes.max' => 'Las notas no pueden exceder los 1000 caracteres.',
            'delivery_cost.numeric' => 'El costo de entrega debe ser un número.',
            'delivery_cost.min' => 'El costo de entrega no puede ser negativo.',
            'delivery_cost.max' => 'El costo de entrega no puede exceder 999,999.99.',
            'discount.numeric' => 'El descuento debe ser un número.',
            'discount.min' => 'El descuento no puede ser negativo.',
            'discount.max' => 'El descuento no puede exceder el 100%.',
        ];
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array
     */
    public function attributes()
    {
        return [
            'notes' => 'notas',
            'delivery_cost' => 'costo de entrega',
            'discount' => 'descuento',
        ];
    }

    /**
     * Prepare the data for validation.
     *
     * @return void
     */
    protected function prepareForValidation()
    {
        // Convertir valores vacíos a null para campos opcionales
        // Si el campo no viene en el request se conserva el valor guardado (antes
        // caía a 0: un update parcial borraba descuento/envío y cambiaba el total).
        $order = $this->route('order');
        $this->merge([
            'notes' => $this->has('notes') ? ($this->input('notes') ?: null) : ($order ? $order->notes : null),
            'delivery_cost' => $this->has('delivery_cost')
                ? ($this->input('delivery_cost') ? (float) $this->input('delivery_cost') : 0)
                : ($order ? (float) ($order->delivery_cost ?? 0) : 0),
            'discount' => $this->has('discount')
                ? ($this->input('discount') ? (float) $this->input('discount') : 0)
                : ($order ? (float) ($order->discount ?? 0) : 0),
        ]);
    }

   

    /**
     * Get the validated data from the request.
     *
     * @param  string|null  $key
     * @param  mixed  $default
     * @return mixed
     */
    public function validated($key = null, $default = null)
    {
        $validated = parent::validated($key, $default);

        // `date` es NOT NULL: un null explícito no debe pisar la fecha guardada.
        if (is_array($validated) && array_key_exists('date', $validated) && $validated['date'] === null) {
            unset($validated['date']);
        }

        // Calcular el total basado en los detalles de la orden
        if ($this->route('order')) {
            $order = $this->route('order');
            $totalBruto = $order->details()->sum('price_final');
            $deliveryCost = isset($validated['delivery_cost']) ? $validated['delivery_cost'] : 0;
            $discountPercentage = isset($validated['discount']) ? $validated['discount'] : 0;
            
            // Calcular el descuento en monto
            $discountAmount = ($totalBruto * $discountPercentage) / 100;
            
            // Calcular el total final
            $total = $totalBruto + $deliveryCost - $discountAmount;
            
            // Agregar los campos calculados
            $validated['total_bruto'] = round($totalBruto, 2);
            $validated['total'] = round($total, 2);
        }
        
        return $validated;
    }
}
