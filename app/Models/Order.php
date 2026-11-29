<?php

namespace App\Models;

use App\Models\Order_details;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;
use DB;

class Order extends Model
{
  protected $table = 'orders';
  protected $primaryKey = 'id';
  protected $fillable = [
    'date', 'reference_code', 'id_user', 'id_customer', 'notes', 'total', 'invoice_afip', 'nro_afip',
    'print_status', 'total_bruto', 'delivery_cost', 'payment_method','discount', 'status'
  ];

  // Número en el JSON con cualquier driver (el front espera número, no string).
  protected $casts = [
    'total_bruto' => 'float',
    'delivery_cost' => 'float',
  ];

  /**
   * Relaciones para devolver las líneas de un pedido ordenadas por categoría y
   * nombre (ver Order_details::scopeSortedByCategoryAndName) con producto y
   * categoría precargados (sin N+1). Para usar en with()/load().
   *
   * @param array $productColumns columnas de products a cargar (id e id_category siempre)
   */
  public static function sortedDetailsRelations(array $productColumns = ['*']): array
  {
    $product = 'details.product';
    if ($productColumns !== ['*']) {
      $productColumns = array_values(array_unique(array_merge(['id', 'id_category'], $productColumns)));
      $product .= ':' . implode(',', $productColumns);
    }

    return [
      'details' => function ($query) {
        $query->sortedByCategoryAndName();
      },
      $product,
      'details.product.category:id,name',
    ];
  }

  public function details(): HasMany
  {
    return $this->hasMany(Order_details::class, 'id_order', 'id');
  }

  public function customer(): BelongsTo
  {
    return $this->belongsTo(Customer::class, 'id_customer', 'id');
  }

  public function user(): BelongsTo
  {
    return $this->belongsTo(User::class, 'id_user', 'id');
  }

  /**
   * Get the deliveries for the order.
   */
  public function deliveries(): BelongsToMany
  {
    return $this->belongsToMany(Delivery::class, 'delivery_orders')
      ->using(DeliveryOrder::class)
      ->withPivot([
        'sequence',
        'delivery_status',
        'collected_amount',
        'payment_method',
        'payment_reference',
        'observations',
        'delivered_at',
        'failure_reason',
      ])
      ->withTimestamps();
  }

  /**
   * Reparto "principal" del pedido, desde `deliveries` YA cargado (sin queries):
   * el reparto donde quedó entregado (si hubiera más de uno, el más reciente);
   * si nunca se entregó, el más reciente. Recencia: delivery_date y luego id.
   * Devuelve null si no tiene repartos o si la relación no está cargada.
   */
  public function primaryDelivery(): ?Delivery
  {
    if (!$this->relationLoaded('deliveries') || $this->deliveries->isEmpty()) {
      return null;
    }

    $byRecency = $this->deliveries->sort(function (Delivery $a, Delivery $b) {
      $dateA = $a->delivery_date ? $a->delivery_date->format('Y-m-d') : '';
      $dateB = $b->delivery_date ? $b->delivery_date->format('Y-m-d') : '';
      if ($dateA !== $dateB) {
        return strcmp($dateB, $dateA);
      }
      return (int) $b->id <=> (int) $a->id;
    })->values();

    $delivered = $byRecency->first(function (Delivery $delivery) {
      return $delivery->pivot
        && $delivery->pivot->delivery_status === \App\Models\Enums\DeliveryOrderStatus::DELIVERED;
    });

    return $delivered ?: $byRecency->first();
  }

  public function getRecordTitle()
  {
      return 'Pedido del ' . Carbon::parse($this->date)->format('d/m/Y') ;
  }

  public static function getByID($id) {
    return self::where('orders.id', '=', $id)
                ->leftjoin('users','orders.id_user','=','users.id')
                ->leftjoin('customers','orders.id_customer','=','customers.id')
                ->leftjoin('neighborhoods','customers.id_neighborhood','=','neighborhoods.id')
                ->leftjoin('zones','neighborhoods.id_zone','=','zones.id')
                ->select('orders.id', 'orders.date', 'orders.total', 'orders.discount', 'orders.notes', 
                          'orders.total_bruto', 'orders.delivery_cost', 'orders.payment_method',
                          'users.name', 'id_customer', 
                          'customers.name as customer', 'customers.address', 'customers.time_visit', 'customers.cellphone', 
                          'neighborhoods.name as neighborhood', 'zones.name as zone')
                ->first();

  }

  public static function getDetailsByID($id) {
    return self::where('orders.id', '=', $id)
                ->join('order_details','order_details.id_order','=','orders.id')
                ->join('products','order_details.id_product','=','products.id')
                ->select('products.id as id_product','products.name', 'products.type_product', 
                    'order_details.quantity', 'order_details.price_unit', 'order_details.discount', 
                    'order_details.price_final', 'order_details.id', 'order_details.weight')
                
                ->get();

  }

  public static function getDetailsToDelete($id) {
    return self::where('orders.id', '=', $id)
                  ->join('order_details','order_details.id_order','=','orders.id')
                ->pluck('order_details.id')->toArray();

  }

  public function getproductsByID($id) {
    return self::where('sales.id', '=', $id)
                ->join('sale_details','sale_details.id_sale','=','sales.id')
                ->join('products','sale_details.id_product','=','products.id')
                ->distinct()
                ->pluck('products.name')->toArray();

  }

  public static function getReturnDetailsByID($id) {
    return self::where('sales.id', '=', $id)
                ->join('stocks','sales.id_return','=','stocks.id')
                ->join('stock_details','stock_details.id_stock','=','sales.id_return')
                ->join('products','stock_details.id_product','=','products.id')
                ->join('colors','stock_details.id_color','=','colors.id')
                ->select('products.name as product', 'colors.name as color', 'stock_details.size', 'stock_details.quantity' )
                ->get();
  }

  public static function getPaymentDetailsByID($id) {
    return self::where('sales.id', '=', $id)
                ->join('payments','sales.id_payment','=','payments.id')
                ->join('payment_details','payment_details.id_payment','=','payments.id')
                ->select('payment_details.id', 'payment_details.subtotal', 'payment_details.payment_type', 'payment_details.card_type', 'payment_details.card_name', 'payment_details.card_number',  'payment_details.card_lote',  'payment_details.card_cupon',  'payment_details.card_fees' )
                ->get();
  }

  public static function getPaymentByDate($from, $to) {
    return self::join('users','sales.id_user','=','users.id')
                ->join('payments','sales.id_payment','=','payments.id')
                ->join('payment_details','payment_details.id_payment','=','payments.id')
                ->whereBetween('sales.date', [$from, $to])
                ->orderBy('payment_details.payment_type', 'payment_details.card_type','sales.id')
                ->select('sales.id', 'sales.date', 'users.name', 'payment_details.payment_type', 'payment_details.card_type', 'payment_details.subtotal')
                ->get();
  }

  public static function getProductsByDate($date, $zone, $own_product) {
    return self::join('order_details','order_details.id_order','=','orders.id')
                ->join('products','products.id','=','order_details.id_product')
                ->join('categories','products.id_category','=','categories.id')
                ->join('customers','orders.id_customer','=','customers.id')
                ->join('neighborhoods','customers.id_neighborhood','=','neighborhoods.id')
                ->join('zones','neighborhoods.id_zone','=','zones.id')
                ->where('orders.date', $date)
                ->where('zones.id', $zone)
                ->where('products.own_product', $own_product)
                ->orderBy('category')
                ->select('categories.name as category', 'products.name', DB::raw('sum(order_details.quantity) as cant'))
                ->groupBy('category', 'products.name')
                ->get();
  }

  /**
   * Products and quantities to load for a delivery (aggregated by zone, category and product).
   * Zone comes from order's customer neighborhood. Only orders linked via delivery_orders.
   */
  public static function getProductsByDelivery(int $deliveryId)
  {
    return self::query()
      ->join('delivery_orders', function ($join) use ($deliveryId) {
        $join->on('delivery_orders.order_id', '=', 'orders.id')
             ->where('delivery_orders.delivery_id', '=', $deliveryId);
      })
      ->join('customers', 'orders.id_customer', '=', 'customers.id')
      ->join('neighborhoods', 'customers.id_neighborhood', '=', 'neighborhoods.id')
      ->join('zones', 'neighborhoods.id_zone', '=', 'zones.id')
      ->join('order_details', 'order_details.id_order', '=', 'orders.id')
      ->join('products', 'products.id', '=', 'order_details.id_product')
      ->join('categories', 'products.id_category', '=', 'categories.id')
      ->select(
        'zones.name as zone',
        'categories.name as category',
        'products.name',
        DB::raw('SUM(order_details.quantity) as cant')
      )
      ->groupBy('zones.name', 'zones.id', 'categories.name', 'products.name')
      ->orderBy('zone')
      ->orderBy('category')
      ->orderBy('products.name')
      ->get();
  }

  public static function getCustomerByDate($date, $zone) {

    return self::join('customers','orders.id_customer','=','customers.id')
                ->join('neighborhoods','customers.id_neighborhood','=','neighborhoods.id')
                ->join('zones','neighborhoods.id_zone','=','zones.id')
                ->join('users','orders.id_user','=','users.id')
                ->whereDate('orders.date', $date)
                ->where('zones.id', $zone)
                ->orderBy('neighborhoods.name',  'asc')
                ->orderBy('customers.name',  'asc')
                //->groupBy('customers.id')
                //->groupBy('users.id')
                ->select('users.name as user', 'neighborhoods.name as neighborhood', 'customers.address', 'customers.name as customer', 'orders.total as total', 'orders.id as id_order')
                ->get();
  }


  /**
   * Recalcula total_bruto y total desde las líneas, el costo de envío y el
   * descuento general (%). Única fórmula: la usan el ABM de líneas y el update
   * del pedido (antes cambiar descuento/envío dejaba el total viejo y el cargo
   * del reparto usaba ese total).
   */
  public function recalculateTotals(): void
  {
    $totalBruto = $this->details()->sum('price_final');
    $deliveryCost = $this->delivery_cost ?? 0;
    $discountPercentage = $this->discount ?? 0;
    $discountAmount = ($totalBruto * $discountPercentage) / 100;
    $total = $totalBruto + $deliveryCost - $discountAmount;

    $this->update([
      'total_bruto' => round($totalBruto, 2),
      'total' => round($total, 2),
    ]);

    $this->syncPendingCharge();
  }

  /*
  |--------------------------------------------------------------------------
  | Reglas de edición / borrado según el reparto
  |--------------------------------------------------------------------------
  | - No entregado (nunca o fallido): se edita y se borra (se borra también su
  |   cargo, si tuviera). Queda disponible para otro reparto.
  | - Entregado con reparto en curso/finalizado: se edita (el cargo pendiente
  |   sigue el total), no se borra.
  | - Entregado en reparto CERRADO: ni editar ni borrar; se corrige con nota de
  |   crédito/débito en cuenta corriente.
  */

  /** Entregado en algún reparto (cualquier estado del reparto). */
  public function wasDelivered(): bool
  {
    return DeliveryOrder::where('order_id', $this->id)
      ->where('delivery_status', \App\Models\Enums\DeliveryOrderStatus::DELIVERED)
      ->exists();
  }

  /** Entregado en un reparto ya cerrado: contabilizado, no se puede tocar. */
  public function isLockedByClosedDelivery(): bool
  {
    return DeliveryOrder::where('order_id', $this->id)
      ->where('delivery_status', \App\Models\Enums\DeliveryOrderStatus::DELIVERED)
      ->whereHas('delivery', function ($q) {
        $q->where('status', \App\Models\Enums\DeliveryStatus::CLOSED);
      })
      ->exists();
  }

  public const LOCKED_MESSAGE = 'El pedido fue entregado en un reparto cerrado: no se puede modificar. Corregilo con una nota de crédito o débito en la cuenta corriente.';

  /**
   * Bloquea la fila del pedido (serializa con el cierre del reparto, que también
   * la bloquea al generar el cargo) y verifica que se pueda editar.
   * Llamar dentro de una transacción.
   *
   * @throws \DomainException
   */
  public static function lockForEdit(int $orderId): self
  {
    $order = self::whereKey($orderId)->lockForUpdate()->firstOrFail();
    if ($order->isLockedByClosedDelivery()) {
      throw new \DomainException(self::LOCKED_MESSAGE);
    }
    return $order;
  }

  /**
   * El cargo del pedido se genera al finalizar el reparto con el total de ese
   * momento. Mientras siga PENDING (reparto no cerrado), lo mantiene alineado
   * con el total actual. Nunca toca un cargo validado.
   */
  public function syncPendingCharge(): void
  {
    $charges = AccountEntry::where('source_type', 'orders')
      ->where('source_id', $this->id)
      ->where('type', \App\Models\Enums\AccountEntryType::CHARGE)
      ->where('validation_status', \App\Models\Enums\AccountEntryValidationStatus::PENDING)
      ->get();

    foreach ($charges as $charge) {
      if (abs((float) $charge->amount - (float) $this->total) > 0.001) {
        $charge->update(['amount' => $this->total]);
      }
    }
  }
}
