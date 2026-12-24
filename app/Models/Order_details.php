<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class Order_details extends Model
{
  protected $table = 'order_details';
  protected $primaryKey = 'id';
  protected $fillable = [
      'id_order', 'id_product', 'promotion_id', 'promotion_snapshot', 'quantity', 'discount', 'price_unit', 'price_final', 'weight'
  ];

  protected $casts = [
      'promotion_snapshot' => 'array',
  ];

  // cost_unit no es fillable (no lo elige el cliente: lo pone snapshotCost)
  // ni se serializa: el costo solo lo ven admin/administración, vía el reporte
  // de rentabilidad. Ojo: /details devuelve el modelo crudo en el listado.
  protected $hidden = ['cost_unit'];

  /**
   * Snapshot del costo en cada alta o edición de la línea (también si cambia
   * el producto). Es el único camino de escritura de líneas: no hay inserts
   * masivos ni DB::table('order_details') en la app. El backfill
   * (2026_12_06_100001) escribe con el query builder base, sin pasar por acá.
   */
  protected static function booted()
  {
      static::saving(function (Order_details $detail) {
          $detail->snapshotCost();
      });

      // Stock (antes triggers tr_update_stock_af_order y
      // tr_update_stock_af_delete_order; ver Product::moveStock). Los
      // llamadores escriben dentro de una transacción (OrdersDetailsController,
      // OrdersController::destroy), así la línea y el stock van juntos.
      static::created(function (Order_details $detail) {
          $detail->takeStock();
      });
      static::updating(function (Order_details $detail) {
          $detail->stockBeforeWrite = $detail->lockedStoredLine();
      });
      static::updated(function (Order_details $detail) {
          $detail->moveStockForEdit();
      });
      static::deleting(function (Order_details $detail) {
          $detail->stockBeforeWrite = $detail->lockedStoredLine();
      });
      static::deleted(function (Order_details $detail) {
          $detail->returnStock();
      });
  }

  /**
   * Línea guardada (id_product, quantity) leída con lock justo antes de editar
   * o borrar: es el OLD real del trigger, aunque el modelo se haya cargado antes
   * de que otro request cambiara la línea.
   *
   * @var object|null
   */
  private $stockBeforeWrite = null;

  /** Alta de línea: el pedido se lleva la cantidad (stock -= quantity). */
  public function takeStock(): void
  {
      Product::moveStock($this->id_product, -1 * $this->quantity);
  }

  /** Borrado de línea: vuelve la cantidad que tenía guardada (stock += quantity). */
  public function returnStock(): void
  {
      $old = $this->stockBeforeWrite;
      $this->stockBeforeWrite = null;
      if ($old) {
          Product::moveStock($old->id_product, $old->quantity);
      }
  }

  /**
   * Edición de línea (antes no había trigger y el stock quedaba mal): si cambia
   * la cantidad o el producto, es como borrar la línea vieja y cargar la nueva.
   */
  public function moveStockForEdit(): void
  {
      $old = $this->stockBeforeWrite;
      $this->stockBeforeWrite = null;
      if (! $old) {
          return;
      }

      $sameProduct = (int) $old->id_product === (int) $this->id_product;
      if ($sameProduct && abs((float) $old->quantity - (float) $this->quantity) < 0.001) {
          return;
      }

      Product::moveStock($old->id_product, $old->quantity);
      Product::moveStock($this->id_product, -1 * $this->quantity);
  }

  /**
   * @return object|null
   */
  private function lockedStoredLine()
  {
      return DB::table($this->getTable())
          ->where('id', $this->getKey())
          ->lockForUpdate()
          ->first(['id_product', 'quantity']);
  }

  /**
   * cost_unit = products.price_purchase vigente (por kg en productos por peso,
   * igual que price_unit). Costo 0 o sin producto => NULL (desconocido): un
   * costo 0 inflaría el margen al 100 %.
   */
  public function snapshotCost(): void
  {
      $cost = $this->id_product
          ? Product::withTrashed()->whereKey($this->id_product)->value('price_purchase')
          : null;

      $this->cost_unit = self::normalizeCost($cost);
  }

  /**
   * Costo utilizable o null: los costos <= 0 o vacíos se guardan como NULL.
   *
   * @param mixed $cost
   */
  public static function normalizeCost($cost): ?string
  {
      if ($cost === null || $cost === '' || (float) $cost <= 0) {
          return null;
      }

      return number_format((float) $cost, 2, '.', '');
  }

  public function getRecordTitle()
  {
      return 'Pedido del ' . Carbon::parse($this->date)->format('d/m/Y') ;
  }

  /**
   * Calculate the final price based on quantity, unit price and discount percentage.
   *
   * @param float $quantity
   * @param float $priceUnit
   * @param float $discountPercentage
   * @return float
   */
  public static function calculateFinalPrice(float $quantity, float $priceUnit, float $discountPercentage = 0): float
  {
      // Calcular el subtotal (cantidad * precio unitario)
      $subtotal = $quantity * $priceUnit;
      
      // Calcular el descuento en monto
      $discountAmount = ($subtotal * $discountPercentage) / 100;
      
      // Calcular el precio final (subtotal - descuento)
      $finalPrice = $subtotal - $discountAmount;
      
      // Redondear a 2 decimales
      return round($finalPrice, 2);
  }

  /**
   * Orden de las líneas dentro de un pedido: categoría del producto (nombre),
   * luego nombre del producto, desempate por id de línea (orden estable).
   * Las líneas sin categoría (producto sin id_category o categoría borrada)
   * van al final. Mismo criterio que los reportes de Order
   * (getProductsByDate / getProductsByDelivery: categories.name, products.name),
   * con LEFT JOIN para no perder líneas sin categoría.
   *
   * Se usa como constraint del eager load de `details`
   * (ver Order::sortedDetailsRelations) y en el listado de /details?id_order=.
   */
  public function scopeSortedByCategoryAndName($query)
  {
      return $query
          ->leftJoin('products as sort_products', 'sort_products.id', '=', 'order_details.id_product')
          ->leftJoin('categories as sort_categories', function ($join) {
              $join->on('sort_categories.id', '=', 'sort_products.id_category')
                   ->whereNull('sort_categories.deleted_at');
          })
          ->select('order_details.*')
          ->orderByRaw('CASE WHEN sort_categories.id IS NULL THEN 1 ELSE 0 END')
          ->orderBy('sort_categories.name')
          ->orderBy('sort_products.name')
          ->orderBy('order_details.id');
  }

  /**
   * Get the product relationship.
   *
   * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
   */
  public function product()
  {
      return $this->belongsTo(Product::class, 'id_product', 'id');
  }

  /**
   * Get the order relationship.
   *
   * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
   */
  public function order()
  {
      return $this->belongsTo(Order::class, 'id_order', 'id');
  }

  /**
   * Get the promotion relationship.
   *
   * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
   */
  public function promotion()
  {
      return $this->belongsTo(Promotion::class, 'promotion_id');
  }

}
