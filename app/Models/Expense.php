<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Gasto (módulo de gastos v1). Puede pertenecer a un reparto (delivery_id) o ser
 * general (delivery_id null). Reemplaza a deliveries.expenses_amount como fuente
 * de verdad; la columna queda intacta por compatibilidad. Ver docs/module/gastos.
 */
class Expense extends Model
{
    protected $table = 'expenses';

    protected $fillable = [
        'date',
        'amount',
        'category',
        'payment_method',
        'notes',
        'delivery_id',
        'user_id',
    ];

    protected $casts = [
        'date' => 'date',
        'amount' => 'decimal:2',
    ];

    /**
     * Guarda solo la fecha (Y-m-d): sin hora, la comparación por rango en la base es exacta.
     *
     * @param mixed $value
     */
    public function setDateAttribute($value): void
    {
        $this->attributes['date'] = Carbon::parse($value)->format('Y-m-d');
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class, 'delivery_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
