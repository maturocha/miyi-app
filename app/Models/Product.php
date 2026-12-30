<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Carbon\Carbon;
use DB;

class Product extends Model
{
  use SoftDeletes;

  protected $table = 'products';
  protected $primaryKey = 'id';
  protected $fillable = [
      'name', 'description', 'price_unit', 'stock', 'id_category', 'interval_quantity', 'own_product',
      'code_miyi', 'price_purchase', 'percentage_may', 'percentage_min', 'price_min', 'bulto', 'show_store',
      'min_stock', 'type_product'
  ];
  protected $dates = ['deleted_at'];
  protected $hidden = ['created_at', 'updated_at'];

  /**
   * Contexto del próximo cambio de precio, lo setea ProductService antes de
   * guardar y lo lee ProductObserver para escribir product_prices
   * (['source' => ..., 'id_user' => ..., 'id_stock_detail' => ...]). No es una
   * columna: es una propiedad PHP, Eloquent no la persiste. Sin contexto, el
   * observer asume manual_edit con el usuario autenticado.
   *
   * @var array|null
   */
  public $priceChangeContext = null;

  /**
   * Stock de un producto de terceros (own_product = 0): no se lleva stock, la
   * cantidad es infinita. El -1 es el sentinela histórico que ya usaban los
   * listados (`stock <> 0` para terceros) y los triggers; ahora no se mueve.
   */
  const UNLIMITED_STOCK = -1;

  /**
   * products.stock vive en código (antes, triggers de MariaDB; ver
   * 2026_12_24_100000_drop_stock_triggers). Equivale a
   * tr_set_own_product_af_create_product / _af_update_product: al crear, y al
   * cambiar own_product, el stock arranca en 0 (propio) o en -1 (terceros), sin
   * importar lo que venga en los datos.
   */
  protected static function booted()
  {
      static::creating(function (Product $product) {
          $product->resetStockForOwnership();
      });

      static::updating(function (Product $product) {
          if ($product->ownProductChanged()) {
              $product->resetStockForOwnership();
          }
      });
  }

  public function resetStockForOwnership(): void
  {
      // Sin own_product la base usa el default de la columna (1, propio).
      $own = $this->own_product === null ? true : self::isOwn($this->own_product);
      $this->stock = $own ? 0 : self::UNLIMITED_STOCK;
  }

  /**
   * Por valor, no por isDirty(): el ABM manda own_product como true/"1" y el
   * original viene de la base como 1; Eloquent lo marca dirty sin que cambie.
   */
  private function ownProductChanged(): bool
  {
      return self::isOwn($this->own_product) !== self::isOwn($this->getOriginal('own_product'));
  }

  /**
   * @param mixed $ownProduct true/false, 1/0, "1"/"0" (lo que acepta la regla boolean)
   */
  private static function isOwn($ownProduct): bool
  {
      return (bool) (int) $ownProduct;
  }

  /**
   * Mueve products.stock en $delta unidades (positivo suma, negativo resta) con
   * un UPDATE atómico (`stock = stock + ?` en SQL, sin leer antes), así dos
   * movimientos concurrentes no se pisan. Llamarlo dentro de la misma
   * transacción que la escritura que lo origina.
   *
   * - Productos de terceros: no se mueve (stock infinito, queda en -1).
   * - Incluye productos borrados (soft delete), como hacían los triggers.
   * - No toca updated_at (los triggers tampoco).
   * - products.stock es INT y las cantidades de pedido son DECIMAL(8,2): la base
   *   redondea cada movimiento igual que lo hacía el trigger.
   *
   * @param int|string $productId
   * @param int|float|string $delta tal como viene de la base (p. ej. "1.50")
   */
  public static function moveStock($productId, $delta): void
  {
      if (! is_numeric($delta) || (float) $delta == 0.0) {
          return;
      }

      $query = DB::table('products')->where('id', $productId)->where('own_product', 1);

      if ((float) $delta > 0) {
          $query->increment('stock', $delta);
      } else {
          $query->decrement('stock', ltrim((string) $delta, '-'));
      }
  }

  public function getRecordTitle()
  {
      return $this->name;
  }

  public function category()
  {
      return $this->belongsTo(Category::class, 'id_category');
  }

  public static function inStock() {
    return self::select('products.id as id', 'products.name as name', 'products.code_miyi as code', 'products.stock', 'products.price_unit', 'products.interval_quantity', 'products.own_product', 'products.bulto')
                ->groupBy('products.id')
                ->orderBy('products.name')
                ->havingRaw('(products.stock > 0) AND (products.own_product = 1) OR ((products.stock <> 0) AND (products.own_product = 0))')
                ->get();
  }

  public static function inLowStock($min) {
    return self::select('products.id as id', 'products.name as name', 'products.code_miyi as code', 'products.stock', 'products.price_unit', 'products.interval_quantity', 'products.own_product', 'products.bulto')
                ->where('products.stock', '>=', 0)
                ->whereRaw('products.stock <= products.min_stock')
                //->where('products.stock', '<=', 'products.min_stock')
                ->where('products.own_product', '=', 1)
                ->groupBy('products.id')
                ->orderBy('products.stock', 'asc')
                
                ->get();
  }

  public static function inStockStore() {
    return self::select('categories.name as category','products.id as id', 
                        'products.name as name', 'products.code_miyi as code', 
                        'products.stock', 'products.price_min as price', 'products.own_product', 
                        'products.interval_quantity', 'products.bulto',
                        DB::raw("CONCAT('https://admin.distribuidoramiyi.com.ar', images.path) AS img") )
                ->join('categories','products.id_category','=','categories.id')
                ->leftjoin('images','products.id','=','images.id_product')
                ->where('show_store','=', 1)
                ->where(function($queryContainer){
                  $queryContainer->where(function($q){
                      $q->where('stock','>',0)
                          ->where('own_product','=',1);
                      })
                      ->orwhere(function($q){
                          $q->where('stock','<>',0)
                          ->where('own_product','=', 0);
                          });    
                  })
                //->groupBy('products.id')
                ->orderBy('products.name')
                ->get();
  }

  public static function listStock($price = 'price_unit', $exclude_category = false) {
    return self::select('products.id as id', 'products.name as name', 'products.stock', 'products.' . $price, 'products.interval_quantity', 'products.own_product', 'categories.name as category')
                ->join('categories','products.id_category','=','categories.id')
                ->groupBy('products.id')
                ->orderBy('categories.name')
                ->orderBy('products.name')
                ->havingRaw('products.stock <> 0')
                ->when($exclude_category, function ($q, $exclude_category) {
                  return $q->where('categories.name', '<>', $exclude_category);
                })
                ->get();
  }

  public static function sales() {
    return self::select('products.id', 'products.name')
                ->join('sale_details','products.id','=','sale_details.id_product')
                ->groupBy('products.id')
                ->havingRaw('sum(sale_details.quantity) > 0')
                ->get();
  }

  public static function getByID($id) {
    return self::where('products.id', '=', $id)
                ->join('categories','products.id_category','=','categories.id')
                ->select('products.id', 'products.name', 'products.description', 'products.price_unit', 'products.interval_quantity', 'own_product',
                        'products.stock', 'categories.name as category', 'code_miyi', 'price_purchase', 'percentage_may', 'percentage_min', 'price_min', 'bulto', 'show_store', 'min_stock')
                ->first();

  }

  public static function getStockByProductID($id)
  {
    return self::where('id_product', '=', $id)
                    ->join('product_in_stock','products.id','=','product_in_stock.id_product')
                    ->join('colors','product_in_stock.id_color','=','colors.id')
                    ->select('product_in_stock.size', 'colors.name','colors.id as id_color', DB::raw('sum(product_in_stock.stock_actual) as cant'))
                    ->groupBy('product_in_stock.size', 'colors.name', 'colors.id')
                    ->orderByRaw(\DB::raw("FIND_IN_SET(size, 'unico,xs,s,m,l,xl, 34, 35, 36, 37, 38, 39, 40' )"))
                    ->havingRaw('sum(product_in_stock.stock_actual) > 0')
                    ->get();

  }

  public static function getProductSoldByDate($from, $to) {
    return self::join('sale_details','products.id','=','sale_details.id_product')
                ->join('sales','sales.id','=','sale_details.id_sale')
                ->join('categories','products.id_category','=','categories.id')
                ->join('colors','sale_details.id_color','=','colors.id')
                ->whereBetween('sales.date', [$from, $to])
                ->select('products.id', 'sales.date', 'products.name as product', 'categories.name as category', 'sale_details.size', 'colors.name as color', 'sale_details.quantity')
                ->get();
  }

  public static function getProductChargeByDate($from, $to) {
    return self::join('stock_details','products.id','=','stock_details.id_product')
                ->join('stocks','stocks.id','=','stock_details.id_stock')
                ->join('categories','products.id_category','=','categories.id')
                ->join('colors','stock_details.id_color','=','colors.id')
                ->whereBetween('stocks.date', [$from, $to])
                ->select('products.id', 'stocks.date', 'products.name as product', 'categories.name as category', 'stock_details.size', 'colors.name as color', 'stock_details.quantity')
                ->get();
  }

  // public static function getStockMoving($id, $from, $to, $options) {
  //   return self::join('stock_details','products.id','=','stock_details.id_product')
  //               ->join('stocks','stocks.id','=','stock_details.id_stock')
  //               ->join('categories','products.id_category','=','categories.id')
  //               ->join('colors','stock_details.id_color','=','colors.id')
  //               ->when($id, function ($q, $id) {
  //                 return $q->where('products.id', '=', $id);
  //               })
  //               ->whereIn('stocks.type', $options)
  //               ->whereBetween('stocks.date', [$from, $to])
  //               ->orderBy('stocks.date')
  //               ->select('stocks.date', 'stocks.id', 'products.name as product', 'stocks.type', 'categories.name as category', 'stock_details.size', 'colors.name as color', 'stock_details.quantity')
  //               ->get();

  // }

  public static function getSalesMoving($id, $from, $to) {
    return self::join('sale_details','products.id','=','sale_details.id_product')
                ->join('sales','sales.id','=','sale_details.id_sale')
                ->join('categories','products.id_category','=','categories.id')
                ->join('colors','sale_details.id_color','=','colors.id')
                ->when($id, function ($q, $id) {
                  return $q->where('products.id', '=', $id);
                })
                ->whereBetween('sales.date', [$from, $to])
                ->orderBy('sales.date')
                ->select('sales.date', 'sales.id', 'products.name as product', 'categories.name as category', 'sale_details.size', 'colors.name as color', 'sale_details.quantity')
                ->get();

  }

  public function images()
  {
    return $this->hasMany(Image::class, 'id_product')->orderBy('id');
  }

  public function getImages() {
    return self::join('images','products.id','=','images.id_product')
                ->where('products.id', '=', $this->id)
                ->select('images.path')
                ->first();

  }

  /**
   * Base query for this product's stock movements (joins only, no select/order/group/limit).
   */
  private function stockMovingBaseQuery() {
    return self::join('stock_details','products.id','=','stock_details.id_product')
                ->join('stocks','stock_details.id_stock','=','stocks.id')
                ->where('products.id', '=', $this->id);
  }

  public function stockMoving($limit = 20) {
    return $this->stockMovingBaseQuery()
                ->select('stocks.id', 'stocks.created_at as date', DB::raw('SUM(stock_details.quantity) as quantity'), 'stocks.type as type')
                ->orderBy('stocks.created_at', 'DESC')
                ->groupBy('stock_details.id')
                ->take($limit)->get();

  }

  /**
   * Total number of stock movement groups for this product. Deliberately not using
   * ->paginate()/->count() on the grouped query: Eloquent's automatic count query does not
   * strip an existing groupBy, so it would return the row count of a single group instead of
   * the number of groups.
   */
  public function stockMovingTotal(): int {
    return $this->stockMovingBaseQuery()->distinct()->count('stock_details.id');
  }

  /**
   * Paginated stock movements for this product (manual skip/take, since groupBy breaks
   * Eloquent's automatic paginate() count).
   */
  public function stockMovingPaginated(int $perPage, int $page): array {
    $items = $this->stockMovingBaseQuery()
                ->select('stocks.id', 'stocks.created_at as date', DB::raw('SUM(stock_details.quantity) as quantity'), 'stocks.type as type')
                ->orderBy('stocks.created_at', 'DESC')
                ->groupBy('stock_details.id')
                ->skip(($page - 1) * $perPage)
                ->take($perPage)
                ->get();

    return ['items' => $items, 'total' => $this->stockMovingTotal()];
  }

  /**
   * Base query for this product's order (sales) movements.
   */
  private function orderMovingBaseQuery() {
    return self::join('order_details','products.id','=','order_details.id_product')
                ->join('orders','order_details.id_order','=','orders.id')
                ->where('products.id', '=', $this->id);
  }

  public function orderMoving($limit = 20) {
    return $this->orderMovingBaseQuery()
                ->select('orders.created_at as date', 'orders.id', DB::raw('SUM(order_details.quantity) as quantity'))
                ->orderBy('orders.created_at', 'DESC')
                ->groupBy('order_details.id')
                ->take($limit)->get();

  }

  public function orderMovingTotal(): int {
    return $this->orderMovingBaseQuery()->distinct()->count('order_details.id');
  }

  public function orderMovingPaginated(int $perPage, int $page): array {
    $items = $this->orderMovingBaseQuery()
                ->select('orders.created_at as date', 'orders.id', DB::raw('SUM(order_details.quantity) as quantity'))
                ->orderBy('orders.created_at', 'DESC')
                ->groupBy('order_details.id')
                ->skip(($page - 1) * $perPage)
                ->take($perPage)
                ->get();

    return ['items' => $items, 'total' => $this->orderMovingTotal()];
  }

  /**
   * Historial de precios (product_prices), más reciente primero.
   */
  public function prices()
  {
    return $this->hasMany(ProductPrice::class, 'id_product');
  }

  public function priceHistoryQuery()
  {
    return $this->prices()
                ->with('user:id,name')
                ->orderBy('valid_from', 'DESC')
                ->orderBy('id', 'DESC');
  }

  /**
   * Relación con promociones
   */
  public function promotions()
  {
    return $this->belongsToMany(Promotion::class, 'promotion_products');
  }

  /**
   * Relación con promociones activas
   */
  public function activePromotions()
  {
    return $this->promotions()->active()->orderBy('priority');
  }

  /**
   * Obtener promociones disponibles para este producto
   *
   * @return \Illuminate\Database\Eloquent\Collection
   */
  public function getAvailablePromotions()
  {
    return $this->activePromotions()
      ->select('id', 'name', 'type', 'params', 'priority', 'exclusive')
      ->get();
  }

  /**
   * Verificar si el producto tiene promociones activas
   *
   * @return bool
   */
  public function hasActivePromotions()
  {
    return $this->activePromotions()->exists();
  }

}
