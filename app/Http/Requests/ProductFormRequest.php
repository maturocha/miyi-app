<?php

namespace App\Http\Requests;

use App\Services\ProductPriceService;
use Illuminate\Foundation\Http\FormRequest;

class ProductFormRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    protected function prepareForValidation()
    {
        $price_purchase = $this->input('price_purchase');
        $percentage_may = $this->input('percentage_may');
        $percentage_min = $this->input('percentage_min');

        // Los precios de venta no se editan a mano: se recalculan desde costo y
        // porcentajes (lo que mande el front se pisa). Fórmula en ProductPriceService.
        if (is_numeric($price_purchase) && is_numeric($percentage_may) && is_numeric($percentage_min)) {
            $this->merge(ProductPriceService::salePrices($price_purchase, $percentage_may, $percentage_min));
        }
    }

    public function rules()
    {
        return [
            'barcode'         => 'nullable|string|max:191',
            'name'            => 'required|string|max:191',
            'description'     => 'nullable|string|max:191',
            'price_unit'      => 'required|numeric',
            'interval_quantity' => 'required|numeric',
            'own_product'     => 'required|boolean',
            'id_category'     => 'required|exists:categories,id',
            'code_miyi'       => 'required|string|max:191',
            'price_purchase'  => 'required|numeric',
            'percentage_may'  => 'required|numeric|min:0|max:100',
            'percentage_min'  => 'required|numeric|min:0|max:100',
            'price_min'       => 'required|numeric',
            'bulto'           => 'required|numeric',
            'show_store'      => 'required|boolean',
            'min_stock'       => 'required|integer',
            'type_product'    => 'required|string|in:u,w',
        ];
    }
} 