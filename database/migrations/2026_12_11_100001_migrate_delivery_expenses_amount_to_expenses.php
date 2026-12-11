<?php

use App\Models\Delivery;
use App\Models\Enums\ExpenseCategory;
use App\Models\Enums\PaymentMethod;
use App\Models\Expense;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;

/**
 * Copia cada deliveries.expenses_amount > 0 a un gasto de la tabla expenses:
 *   - category = other, payment_method = cash;
 *   - date = deliveries.delivery_date; amount = expenses_amount;
 *   - notes = expenses_notes (null si está vacío);
 *   - delivery_id = el reparto; user_id = su encargado (owner_user_id).
 *
 * Idempotente: un reparto que ya tiene algún gasto en expenses se saltea, así que
 * correrla dos veces no duplica. Las columnas deliveries.expenses_amount y
 * expenses_notes NO se borran ni se modifican.
 *
 * Lee con Eloquent por lotes (keyset por deliveries.id) y, por lote, una sola
 * query para saber qué repartos ya tienen gastos y un solo INSERT multi-fila: sin N+1.
 * Insert sin eventos de modelo (no hay observers sobre Expense).
 *
 * down() no-op: no se puede distinguir lo copiado por esta migración de los gastos
 * cargados después desde la app. Para deshacer el esquema, el down() de
 * 2026_12_11_100000 borra la tabla.
 */
class MigrateDeliveryExpensesAmountToExpenses extends Migration
{
    private const CHUNK = 500;

    public function up()
    {
        $now = Carbon::now()->toDateTimeString();
        $lastId = 0;

        do {
            $deliveries = Delivery::query()
                ->where('expenses_amount', '>', 0)
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->get(['id', 'delivery_date', 'owner_user_id', 'expenses_amount', 'expenses_notes']);

            if ($deliveries->isEmpty()) {
                break;
            }
            $lastId = (int) $deliveries->last()->id;

            $alreadyMigrated = Expense::query()
                ->whereIn('delivery_id', $deliveries->pluck('id')->all())
                ->distinct()
                ->pluck('delivery_id')
                ->map(function ($id) {
                    return (int) $id;
                })
                ->all();

            $rows = [];
            foreach ($deliveries as $delivery) {
                if (in_array((int) $delivery->id, $alreadyMigrated, true)) {
                    continue;
                }

                $notes = trim((string) $delivery->expenses_notes);

                $rows[] = [
                    'date' => $delivery->delivery_date->format('Y-m-d'),
                    // Atributo crudo de la columna (no el accessor `expenses_amount`, que es el
                    // total de la tabla expenses y acá todavía está vacía).
                    'amount' => number_format((float) $delivery->getAttributes()['expenses_amount'], 2, '.', ''),
                    'category' => ExpenseCategory::OTHER,
                    'payment_method' => PaymentMethod::CASH,
                    'notes' => $notes !== '' ? $notes : null,
                    'delivery_id' => (int) $delivery->id,
                    'user_id' => $delivery->owner_user_id ? (int) $delivery->owner_user_id : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if (!empty($rows)) {
                Expense::query()->insert($rows);
            }
        } while ($deliveries->count() === self::CHUNK);
    }

    public function down()
    {
        // No-op a propósito (ver docblock).
    }
}
