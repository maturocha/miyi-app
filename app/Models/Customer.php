<?php

namespace App\Models;

use App\Models\Enums\OrderStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use DB;

use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
  use SoftDeletes;

  protected $table = 'customers';
  protected $primaryKey = 'id';
  // current_balance fuera de fillable: solo lo mueve UpdateCustomerBalanceService
  // (ledger). Con fill($request->all()) un form con saldo viejo lo pisaba.
  protected $fillable = [
        'cuit', 'fullname', 'name', 'email', 'address', 'time_visit', 'id_neighborhood', 'lat', 'long', 'cellphone', 'telephone', 'type', 'birthday'
  ];

  protected $casts = [
        'current_balance' => 'decimal:2',
        'birthday' => 'date:Y-m-d',
  ];

  public function neighborhood()
  {
    return $this->belongsTo(Neighborhood::class, 'id_neighborhood', 'id');
  }

  public function orders()
  {
    return $this->hasMany(Order::class, 'id_customer', 'id');
  }

  public function accountEntries()
  {
    return $this->hasMany(AccountEntry::class, 'customer_id', 'id');
  }


  /**
   * Sorteos: clientes con al menos un pedido no cancelado cuya fecha (orders.date)
   * cae en alguno de los meses indicados del año. Agrega orders_count con esos
   * mismos pedidos. Los clientes soft-deleted quedan afuera por el SoftDeletes.
   * Status NULL (pedidos legacy) cuenta como no cancelado, igual que en Inicio.
   *
   * @param int[] $months meses 1..12
   */
  public function scopeWithOrdersInMonths(Builder $query, int $year, array $months): Builder
  {
    $constraint = function ($orders) use ($year, $months) {
      self::constrainOrdersToMonths($orders, $year, $months);
    };

    return $query
      ->whereHas('orders', $constraint)
      ->withCount(['orders' => $constraint]);
  }

  /**
   * Pedidos no cancelados con fecha dentro de los meses dados. Rangos
   * [primer día, primer día del mes siguiente) sobre orders.date, para usar índice.
   */
  public static function constrainOrdersToMonths($orders, int $year, array $months): void
  {
    $orders
      ->where(function ($q) {
        $q->whereNull('orders.status')->orWhere('orders.status', '<>', OrderStatus::CANCELLED);
      })
      ->where(function ($q) use ($year, $months) {
        foreach ($months as $month) {
          $from = Carbon::create($year, (int) $month, 1)->startOfDay();
          $to = $from->copy()->addMonthNoOverflow();
          $q->orWhere(function ($range) use ($from, $to) {
            $range->where('orders.date', '>=', $from->format('Y-m-d'))
              ->where('orders.date', '<', $to->format('Y-m-d'));
          });
        }
      });
  }

  /**
   * Participantes del sorteo, ordenados alfabéticamente por name (desempate por id).
   *
   * @param int[] $months
   */
  public static function raffleParticipants(int $year, array $months): Collection
  {
    return self::query()
      ->withOrdersInMonths($year, $months)
      ->orderBy('customers.name')
      ->orderBy('customers.id')
      ->get(['customers.id', 'customers.name', 'customers.cellphone', 'customers.telephone', 'customers.address']);
  }

  /**
   * Elige $count ganadores distintos con Fisher-Yates parcial sobre random_int
   * (CSPRNG). No persiste nada.
   */
  public static function drawRaffleWinners(Collection $participants, int $count): Collection
  {
    $pool = $participants->values()->all();
    $total = count($pool);
    if ($count < 1 || $count > $total) {
      throw new \InvalidArgumentException('La cantidad de ganadores debe estar entre 1 y el total de participantes.');
    }

    for ($i = 0; $i < $count; $i++) {
      $j = random_int($i, $total - 1);
      $tmp = $pool[$i];
      $pool[$i] = $pool[$j];
      $pool[$j] = $tmp;
    }

    return collect(array_slice($pool, 0, $count));
  }

  /**
   * Nombre para mostrar en el sorteo: primer nombre + inicial del apellido
   * (última palabra) con punto. "Juan Pérez" -> "Juan P."; un solo nombre queda igual.
   */
  public function getDisplayNameAttribute(): string
  {
    $parts = preg_split('/\s+/u', trim((string) $this->name), -1, PREG_SPLIT_NO_EMPTY);
    if (! $parts) {
      return '';
    }
    if (count($parts) === 1) {
      return $parts[0];
    }

    $last = $parts[count($parts) - 1];

    return $parts[0] . ' ' . mb_strtoupper(mb_substr($last, 0, 1, 'UTF-8'), 'UTF-8') . '.';
  }

  /**
   * Formato de participante/ganador en la API de sorteos.
   */
  public function toRaffleParticipant(): array
  {
    return [
      'id' => (int) $this->id,
      'name' => $this->name,
      'display_name' => $this->display_name,
      'phone' => $this->cellphone ?: $this->telephone,
      'address' => $this->address,
      'orders_count' => (int) $this->orders_count,
    ];
  }

  public function getRecordTitle()
  {
      return $this->name;
  }

  public function getAll()
  {
      return $this->name;
  }

  public static function getByID($id)
  {
    return self::join('neighborhoods','customers.id_neighborhood','=','neighborhoods.id')
                ->where('customers.id', '=', $id)
                ->select('customers.*', 'neighborhoods.name as neighborhood')
                ->first();
  }

  public function getProductRanking(int $top = 20)
  {
      return $this->where('customers.id', '=', $this->id)
                  ->join('orders','orders.id_customer','=','customers.id')
                  ->join('order_details','orders.id','=','order_details.id_order')
                  ->join('products','order_details.id_product','=','products.id')
                  ->select('products.name', DB::raw('ROUND(SUM(order_details.price_final * ((100 - order_details.discount)/100) * ((100 - orders.discount)/100) ) , 2) as total'))
                  ->orderByRaw('total DESC')
                  ->groupBy('products.id')
                  ->take($top)->get();
  }

  

}
