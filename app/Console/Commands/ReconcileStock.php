<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Corrección de datos de una sola vez, después de sacar los triggers de stock
 * (2026_12_24_100000). No es una migración: se revisa con --dry-run y se corre
 * a mano.
 *
 * 1. Terceros (own_product = 0): stock infinito, el valor tiene que ser -1. Los
 *    triggers sumaban y restaban igual, así que hoy tienen cualquier valor
 *    (-57, 0, 12...). Se ponen en -1. Siempre.
 *
 * 2. Propios (own_product = 1), solo con --own: stock = suma de ingresos/egresos
 *    (stock_details) menos lo vendido (order_details). Corrige lo que dejaron
 *    mal las ediciones de líneas de pedido, que no tenían trigger. Revisar el
 *    --dry-run antes: el cálculo asume que el stock arrancó en 0 al crear el
 *    producto (lo forzaba el trigger) y no sabe si el producto pasó de terceros
 *    a propio en algún momento (en ese cambio el trigger lo ponía en 0 y la
 *    historia anterior no cuenta). Esos productos van a aparecer con diferencia.
 *
 * Incluye productos borrados (soft delete). No toca updated_at.
 */
class ReconcileStock extends Command
{
    protected $signature = 'stock:reconcile
        {--dry-run : Solo muestra qué cambiaría, no escribe}
        {--own : Recalcula también los productos propios desde los movimientos}';

    protected $description = 'Pone en -1 el stock de productos de terceros y, con --own, recalcula el de los propios';

    public function handle()
    {
        $dryRun = (bool) $this->option('dry-run');

        $thirdParty = DB::table('products')
            ->where('own_product', 0)
            ->where('stock', '<>', Product::UNLIMITED_STOCK)
            ->orderBy('id')
            ->get(['id', 'name', 'stock']);

        $this->info('Terceros con stock distinto de ' . Product::UNLIMITED_STOCK . ': ' . $thirdParty->count());
        $this->table(['id', 'producto', 'stock actual', 'stock nuevo'], $thirdParty->map(function ($p) {
            return [$p->id, $p->name, $p->stock, Product::UNLIMITED_STOCK];
        })->all());

        $own = collect();
        if ($this->option('own')) {
            $own = $this->ownProductsOutOfLedger();
            $this->info('Propios con stock distinto de sus movimientos: ' . $own->count());
            $this->table(['id', 'producto', 'stock actual', 'stock nuevo'], $own->map(function ($p) {
                return [$p->id, $p->name, $p->stock, $p->expected];
            })->all());
        }

        if ($dryRun) {
            $this->warn('--dry-run: no se escribió nada.');

            return 0;
        }

        DB::transaction(function () use ($thirdParty, $own) {
            if ($thirdParty->isNotEmpty()) {
                DB::table('products')
                    ->whereIn('id', $thirdParty->pluck('id')->all())
                    ->where('own_product', 0)
                    ->update(['stock' => Product::UNLIMITED_STOCK]);
            }
            foreach ($own as $p) {
                DB::table('products')->where('id', $p->id)->where('own_product', 1)->update(['stock' => $p->expected]);
            }
        });

        $this->info('Listo: ' . $thirdParty->count() . ' terceros y ' . $own->count() . ' propios actualizados.');

        return 0;
    }

    /**
     * @return \Illuminate\Support\Collection
     */
    private function ownProductsOutOfLedger()
    {
        $in = DB::table('stock_details')
            ->select('id_product', DB::raw('SUM(quantity) as qty'))
            ->groupBy('id_product');
        $out = DB::table('order_details')
            ->select('id_product', DB::raw('SUM(quantity) as qty'))
            ->groupBy('id_product');

        return DB::table('products as p')
            ->leftJoinSub($in, 'sin', 'sin.id_product', '=', 'p.id')
            ->leftJoinSub($out, 'sout', 'sout.id_product', '=', 'p.id')
            ->where('p.own_product', 1)
            ->orderBy('p.id')
            ->get(['p.id', 'p.name', 'p.stock', DB::raw('COALESCE(sin.qty, 0) - COALESCE(sout.qty, 0) as ledger')])
            ->map(function ($p) {
                $p->expected = (int) round((float) $p->ledger);

                return $p;
            })
            ->filter(function ($p) {
                return (int) $p->stock !== $p->expected;
            })
            ->values();
    }
}
