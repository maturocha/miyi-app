<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;
use DB;

class Stock extends Model
{
  protected $table = 'stocks';
  protected $primaryKey = 'id';
  protected $fillable = [
      'date', 'id_user', 'type', 'notes'
  ];

  /**
   * Borrar un movimiento borra sus líneas una por una con Eloquent, así cada
   * una revierte su stock (Stock_details::booted). La relación se llama lines()
   * porque el listado y el detalle ya usan `details` como atributo. La FK
   * stock_details.id_stock es RESTRICT (2026_12_24_100001): un borrado de la
   * cabecera sin pasar por acá falla en vez de dejar el stock corrido.
   */
  protected static function booted()
  {
      static::deleting(function (Stock $stock) {
          $stock->lines()->orderBy('id')->get()->each->delete();
      });
  }

  public function lines()
  {
      return $this->hasMany(Stock_details::class, 'id_stock');
  }

  public function getRecordTitle()
  {
      return 'Carga de stock del ' . Carbon::parse($this->date)->format('d/m/Y') ;
  }

  /**
   * Movimientos para el listado (sin `details`): solo los que tienen al menos
   * un detalle, igual que el INNER JOIN anterior (el join a products no filtra:
   * FK stock_details_id_product_foreign). Los nombres se agregan después con
   * getDetailsNamesByIds() solo para la página (F2-10).
   */
  public static function getAll() {
    return self::join('users','stocks.id_user','=','users.id')
                ->whereExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('stock_details')
                        ->whereColumn('stock_details.id_stock', 'stocks.id');
                })
                ->select('stocks.id', 'stocks.date', 'stocks.type', 'stocks.notes', 'users.name');

  }

  /**
   * id_stock => "Producto A, Producto B" (orden de stock_details.id, como el
   * group_concat del listado anterior).
   */
  public static function getDetailsNamesByIds(array $ids) {
    return DB::table('stock_details')
                ->join('products','stock_details.id_product','=','products.id')
                ->whereIn('stock_details.id_stock', $ids)
                ->groupBy('stock_details.id_stock')
                ->select('stock_details.id_stock',
                DB::raw('group_concat(products.name order by stock_details.id separator ", ") AS details'))
                ->pluck('details', 'id_stock');

  }

  public static function getByID($id) {
    return self::where('stocks.id', '=', $id)
                ->join('users','stocks.id_user','=','users.id')
                ->select('stocks.id', 'stocks.date', 'stocks.type', 'stocks.notes', 'users.name')
                ->first();

  }

  public static function getDetailsByID($id) {
    return self::where('stocks.id', '=', $id)
                ->join('stock_details','stock_details.id_stock','=','stocks.id')
                ->join('products','stock_details.id_product','=','products.id')
                ->join('providers','stock_details.id_provider','=','providers.id')
                ->select('products.name as product', 'stock_details.quantity','stock_details.price_purchase', 'stock_details.bulto_reference', 'stock_details.due_date', 'providers.fullname as provider')
                ->get();

  }

  public function getproductsByID($id) {
    return self::where('stocks.id', '=', $id)
                ->join('stock_details','stock_details.id_stock','=','stocks.id')
                ->join('products','stock_details.id_product','=','products.id')
                ->distinct()
                ->pluck('products.name')->toArray();

  }
}
