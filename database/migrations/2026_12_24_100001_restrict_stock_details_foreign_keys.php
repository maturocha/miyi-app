<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * stock_details.id_stock y stock_details.id_provider pasan de ON DELETE CASCADE
 * a RESTRICT (el default, como order_details.id_order).
 *
 * Con CASCADE, borrar un movimiento (stocks) o un proveedor con forceDelete
 * borraba sus líneas sin revertir products.stock: los borrados en cascada no
 * disparan triggers ni eventos de modelo. Ahora ese borrado falla, y el camino
 * válido es Stock::delete(), que borra las líneas con Eloquent y revierte el
 * stock de cada una. Proveedores usan soft delete, así que no cambia nada para
 * el ABM.
 *
 * Solo estructura, no toca datos. Solo MySQL/MariaDB (en SQLite, tests, las
 * tablas de prueba no tienen estas FK).
 */
class RestrictStockDetailsForeignKeys extends Migration
{
    public function up()
    {
        $this->rebuild('RESTRICT');
    }

    public function down()
    {
        $this->rebuild('CASCADE');
    }

    private function rebuild(string $onDelete): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        Schema::table('stock_details', function (Blueprint $table) {
            $table->dropForeign('stock_details_id_stock_foreign');
            $table->dropForeign('stock_details_id_provider_foreign');
        });

        Schema::table('stock_details', function (Blueprint $table) use ($onDelete) {
            $table->foreign('id_stock', 'stock_details_id_stock_foreign')
                ->references('id')->on('stocks')->onDelete($onDelete);
            $table->foreign('id_provider', 'stock_details_id_provider_foreign')
                ->references('id')->on('providers')->onDelete($onDelete);
        });
    }
}
