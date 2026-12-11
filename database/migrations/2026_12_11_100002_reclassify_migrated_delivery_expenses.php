<?php

use App\Models\Expense;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;

/**
 * Reclasifica los gastos copiados desde deliveries.expenses_amount (2026_12_11_100001),
 * que quedaron en category = other, según su nota. Solo toca filas que cumplen
 * TODAS estas condiciones:
 *   - category = 'other';
 *   - delivery_id no null (gastos de reparto; los generales no se tocan);
 *   - LOWER(TRIM(notes)) exactamente igual a una de las notas de la lista de abajo.
 *
 * Comparación exacta tras LOWER(TRIM()), hecha en PHP: el collation de MySQL
 * (utf8mb4_unicode_ci) es insensible a mayúsculas y acentos, y con eso una nota
 * como "Náfta" matchearía "nafta". Acá: solo se recortan espacios (como TRIM de SQL)
 * y se pasa a minúsculas UTF-8 (como LOWER de SQL), y después igualdad estricta.
 * Las notas mixtas (ej. "gas 19400, nafta 20000") van con la categoría de la
 * lista, y los mixtos que no están en la lista quedan en other para que el dueño
 * los parta a mano.
 *
 * Idempotente: una fila reclasificada ya no tiene category = other, así que no
 * vuelve a matchear. Correrla dos veces no cambia nada.
 *
 * down() vuelve a other solo lo que esta migración pudo tocar: filas con
 * delivery_id no null, category en fuel/vehicle_maintenance/tolls/travel y nota
 * en las listas. No revierte gastos de reparto cargados después desde la app con
 * otra nota, ni gastos generales (delivery_id null).
 *
 * Lee con Eloquent por lotes (chunkById) y actualiza por lote con whereIn: sin N+1.
 */
class ReclassifyMigratedDeliveryExpenses extends Migration
{
    private const CHUNK = 500;

    /** Nota (ya normalizada) => categoría. Las notas se comparan como LOWER(TRIM(notes)). */
    private const NOTE_CATEGORY = [
        'gas' => 'fuel',
        'gas fiorino' => 'fuel',
        'nafta' => 'fuel',
        'nafta fiorino' => 'fuel',
        'combustible' => 'fuel',
        '30 nafta 21 gas' => 'fuel',
        '20 nafta 13.2 gas' => 'fuel',
        'gas 19400, nafta 20000' => 'fuel',
        '9600 gas hoy, 30000 nafta hoy, 16300 gas viernes' => 'fuel',
        'nafta moto, gas fiorino, nafta fiorino' => 'fuel',
        'gomeria fiorino' => 'vehicle_maintenance',
        'parche fiorino' => 'vehicle_maintenance',
        'aire gomas' => 'vehicle_maintenance',
        'liquido frenos' => 'vehicle_maintenance',
        'oblea ema' => 'vehicle_maintenance',
        'peaje' => 'tolls',
        'gatorade' => 'travel',
        'yogurt emi' => 'travel',
    ];

    /** Categorías que up() puede asignar. down() solo revierte estas. */
    private const RECLASSIFIED_CATEGORIES = ['fuel', 'vehicle_maintenance', 'tolls', 'travel'];

    public function up()
    {
        $this->reclassify(function (string $note) {
            return self::NOTE_CATEGORY[$note] ?? null;
        }, 'other');
    }

    public function down()
    {
        $this->reclassify(function (string $note, string $category) {
            // Solo las notas de la lista cuya categoría coincide con la que up() le asigna.
            return (self::NOTE_CATEGORY[$note] ?? null) === $category ? 'other' : null;
        }, null);
    }

    /**
     * Recorre las filas candidatas por lotes y aplica la categoría que resuelve $target.
     *
     * @param callable $target  (string $normalizedNote, string $category) => string|null
     * @param string|null $onlyFrom  categoría de origen; null = filas con category = other
     */
    private function reclassify(callable $target, ?string $onlyFrom): void
    {
        $sourceCategories = $onlyFrom === null ? self::RECLASSIFIED_CATEGORIES : [$onlyFrom];

        $query = Expense::query()
            ->whereIn('category', $sourceCategories)
            ->whereNotNull('delivery_id')
            ->whereNotNull('notes');

        $query->chunkById(self::CHUNK, function ($expenses) use ($target) {
            $updates = [];

            foreach ($expenses as $expense) {
                $note = self::normalize((string) $expense->notes);
                $category = (string) $expense->category;
                $newCategory = $target($note, $category);

                if ($newCategory === null || $newCategory === $category) {
                    continue;
                }
                $updates[$newCategory][] = (int) $expense->id;
            }

            foreach ($updates as $newCategory => $ids) {
                Expense::query()->whereIn('id', $ids)->update([
                    'category' => $newCategory,
                    'updated_at' => Carbon::now(),
                ]);
            }
        });
    }

    /**
     * LOWER(TRIM(notes)) en PHP: recorta solo espacios (como TRIM de SQL) y pasa a
     * minúsculas UTF-8. Ver docblock: la igualdad después es estricta.
     */
    private static function normalize(string $notes): string
    {
        return mb_strtolower(trim($notes, ' '), 'UTF-8');
    }
}
