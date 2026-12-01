<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\PromotionResource;

class ProductResource extends JsonResource
{
    const HISTORY_PRICES_LIMIT = 20;

    public function toArray($request)
    {
        $user = auth()->guard('api')->user();
        $isAdmin = $user && $user->hasRole('admin');
        $isContable = $user && $user->hasRole('administracion');
        $isAdminOrContable = $isAdmin || $isContable;

        // Detectar si es index (listado) o show (vista individual)
        $route = $request->route();
        $routeName = $route ? $route->getName() : '';
        $isShow = $routeName && (str_contains($routeName, 'show') || $route->hasParameter('product'));
        $isIndex = $routeName && (str_contains($routeName, 'index') || (!$isShow && $routeName !== ''));

        // Costo base: admin siempre; administracion solo en el detalle
        // GET /products/{id} (acción show), que usa la carga de stock. No se
        // abre en listado, store/update ni otros endpoints.
        $isShowAction = $route && $route->getActionMethod() === 'show';
        $canSeePurchasePrice = $isAdmin || ($isContable && $isShowAction);

        $data = [
            'id'                => $this->id,
            'barcode'           => $this->barcode,
            'name'              => $this->name,
            'description'       => $this->description,
            'interval_quantity' => $this->interval_quantity,
            'own_product'       => (bool) $this->own_product,
            'no_stock'          => (bool) $this->no_stock,
            'category'          => $this->category->name,
            'id_category'       => $this->id_category,
            'code_miyi'         => $this->code_miyi,
            'price_min'         => $this->price_min,
            'price_unit'        => $this->price_unit,
            'stock'             => $this->stock,
            'bulto'             => $this->bulto,
            'type_product'      => $this->type_product,
            'created_at'        => $this->created_at,
            'updated_at'        => $this->updated_at,
            'image_path'        => ($image = $this->relationLoaded('images') ? $this->images->first() : $this->getImages()) ? $image->path : null,
            'active_promotions' => $this->activePromotions->map(function ($promotion) {
                return [
                    'id' => $promotion->id,
                    'type' => $promotion->type,
                    'name' => $promotion->name,
                    'params' => $promotion->params,
                ];
            }),
        ];

        if ($isAdmin) {
            $data = array_merge($data, [
                'price_purchase' => $this->price_purchase,
                'percentage_may' => $this->percentage_may,
                'percentage_min' => $this->percentage_min,
                'show_store'     => (bool) $this->show_store,
            ]);
        } elseif ($canSeePurchasePrice) {
            $data['price_purchase'] = $this->price_purchase;
        }

        // Información adicional solo para vista individual (show)
        if ($isShow && $isAdminOrContable) {
            $data = array_merge($data, [
                // Últimos HISTORY_PRICES_LIMIT cambios de precio; el resto en
                // GET /products/{id}/price-history.
                'history_prices'  => ProductPriceResource::collection(
                    $this->priceHistoryQuery()->take(self::HISTORY_PRICES_LIMIT)->get()
                )->resolve(),
                'history_prices_total' => $this->prices()->count(),
                'history_stock'   => [
                    'data' => $this->stockMoving(5),
                    'total' => $this->stockMovingTotal(),
                ],
                'history_sales'   => [
                    'data' => $this->orderMoving(5),
                    'total' => $this->orderMovingTotal(),
                ],
                'min_stock'       => $this->min_stock
            ]);
        }
        // Para index, solo agregar min_stock si es admin o contable
        elseif ($isIndex && $isAdminOrContable) {
            $data['min_stock'] = $this->min_stock;
        }

        return $data;
    }
} 