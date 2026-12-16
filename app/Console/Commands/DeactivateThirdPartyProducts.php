<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;

/**
 * Comando de una sola vez: desactiva (soft delete, sin borrar) los productos de
 * terceros (own_product = 0). Todos los productos pasan a tratarse como propios,
 * así que este comando corre una vez por base, no es una migración.
 */
class DeactivateThirdPartyProducts extends Command
{
    /**
     * @var string
     */
    protected $signature = 'products:deactivate-third-party {--dry-run : Muestra cuántos productos se desactivarían, sin tocar la base}';

    /**
     * @var string
     */
    protected $description = 'Desactiva (soft delete, sin borrar) los productos de terceros con own_product = 0. Correr una sola vez por base.';

    /**
     * @return int
     */
    public function handle()
    {
        $dryRun = (bool) $this->option('dry-run');
        $count = Product::deactivateThirdParty($dryRun);

        if ($dryRun) {
            $this->info("Dry run: se desactivarían {$count} productos de terceros (own_product = 0). No se modificó nada.");
        } else {
            $this->info("Se desactivaron {$count} productos de terceros (own_product = 0).");
        }

        return 0;
    }
}
