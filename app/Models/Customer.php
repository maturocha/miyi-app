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
      // Barrio aunque esté soft-deleted: la factura lo muestra igual (leftjoin sin filtro).
      ->with(['neighborhood' => function ($q) {
        $q->withTrashed()->select(['id', 'name']);
      }])
      ->get(['customers.id', 'customers.name', 'customers.cellphone', 'customers.telephone', 'customers.address', 'customers.id_neighborhood']);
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
   * Primera palabra de name (para el mensaje al ganador).
   */
  public function getFirstNameAttribute(): string
  {
    $parts = preg_split('/\s+/u', trim((string) $this->name), -1, PREG_SPLIT_NO_EMPTY);

    return $parts ? $parts[0] : '';
  }

  /**
   * Celular del cliente (customers.cellphone) normalizado para wa.me. No hay
   * flag de WhatsApp en customers: se asume que el celular lo tiene.
   */
  public function getWhatsappPhoneAttribute(): ?string
  {
    return self::normalizeArgentineMobile($this->cellphone);
  }

  /**
   * Celular argentino a formato internacional solo dígitos: 549 + característica
   * + número (10 dígitos entre los dos, sin 0 ni 15). Acepta +54 / 0054 / 54,
   * con o sin 9, el 0 de larga distancia y el 15 después de la característica.
   * Devuelve null si no se puede llevar a 10 dígitos nacionales (por ejemplo,
   * un número sin característica o un placeholder como "000").
   *
   * "0351 15-555-1234" -> "5493515551234"; "+54 9 11 2345-6789" -> "5491123456789".
   */
  public static function normalizeArgentineMobile(?string $raw): ?string
  {
    $digits = preg_replace('/\D+/', '', (string) $raw);
    if ($digits === '') {
      return null;
    }

    // Prefijo internacional: 00 54 / 54, con o sin el 9 de celular.
    if (substr($digits, 0, 2) === '00') {
      $digits = substr($digits, 2);
    }
    if (strlen($digits) >= 12 && substr($digits, 0, 2) === '54') {
      $digits = substr($digits, 2);
      if (strlen($digits) === 11 && $digits[0] === '9') {
        $digits = substr($digits, 1);
      }
    }

    // 0 de larga distancia.
    if (strlen($digits) >= 11 && $digits[0] === '0') {
      $digits = substr($digits, 1);
    }

    // 15 después de la característica (2, 3 o 4 dígitos): 12 -> 10 dígitos.
    if (strlen($digits) === 12) {
      foreach ([2, 3, 4] as $areaLength) {
        if (substr($digits, $areaLength, 2) === '15') {
          $digits = substr($digits, 0, $areaLength) . substr($digits, $areaLength + 2);
          break;
        }
      }
    }

    // 10 dígitos nacionales. Las características no empiezan con 0 y la única
    // que empieza con 1 es 11 (así "15 1234-5678" sin característica no pasa).
    if (strlen($digits) !== 10 || $digits[0] === '0' || ($digits[0] === '1' && $digits[1] !== '1')) {
      return null;
    }

    return '549' . $digits;
  }

  /**
   * Formato de participante/ganador en la API de sorteos. zone = barrio del
   * cliente (neighborhoods.name, el que sale en la factura), no zones.name.
   */
  public function toRaffleParticipant(): array
  {
    return [
      'id' => (int) $this->id,
      'name' => $this->name,
      'display_name' => $this->display_name,
      'first_name' => $this->first_name,
      'phone' => $this->cellphone ?: $this->telephone,
      'whatsapp_phone' => $this->whatsapp_phone,
      'address' => $this->address,
      'zone' => $this->neighborhood ? $this->neighborhood->name : null,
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
