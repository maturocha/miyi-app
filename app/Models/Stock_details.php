<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Stock_details extends Model
{
  protected $table = 'stock_details';
  protected $primaryKey = 'id';
  protected $fillable = [
      'id_stock', 'id_product', 'quantity', 'due_date', 'bulto_reference', 'id_provider', 'price_purchase',
      'update_base_price'
  ];

  /**
   * Stock (antes trigger tr_update_stock: AFTER INSERT stock += quantity; ver
   * Product::moveStock). quantity ya viene con signo: positiva en ingresos,
   * negativa en egresos (StockEntryService). Editar o borrar una línea no
   * tenía trigger; ahora revierte lo que la línea había sumado. La API no
   * permite editar ni borrar movimientos (StockController responde 405), pero
   * cualquier camino Eloquent queda cubierto.
   */
  protected static function booted()
  {
      static::created(function (Stock_details $detail) {
          Product::moveStock($detail->id_product, $detail->quantity);
      });
      static::updating(function (Stock_details $detail) {
          $detail->stockBeforeWrite = $detail->lockedStoredLine();
      });
      static::updated(function (Stock_details $detail) {
          $detail->moveStockForEdit();
      });
      static::deleting(function (Stock_details $detail) {
          $detail->stockBeforeWrite = $detail->lockedStoredLine();
      });
      static::deleted(function (Stock_details $detail) {
          $old = $detail->stockBeforeWrite;
          $detail->stockBeforeWrite = null;
          if ($old) {
              Product::moveStock($old->id_product, -1 * $old->quantity);
          }
      });
  }

  /**
   * Línea guardada leída con lock justo antes de editar o borrar (el OLD real).
   *
   * @var object|null
   */
  private $stockBeforeWrite = null;

  public function stock()
  {
      return $this->belongsTo(Stock::class, 'id_stock');
  }

  private function moveStockForEdit(): void
  {
      $old = $this->stockBeforeWrite;
      $this->stockBeforeWrite = null;
      if (! $old) {
          return;
      }

      $sameProduct = (int) $old->id_product === (int) $this->id_product;
      if ($sameProduct && (int) $old->quantity === (int) $this->quantity) {
          return;
      }

      Product::moveStock($old->id_product, -1 * $old->quantity);
      Product::moveStock($this->id_product, $this->quantity);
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
}
