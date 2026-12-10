<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Costo unitario de la línea de pedido (rentabilidad): copia de
 * products.price_purchase al crear o editar la línea (Order_details::booted).
 * En productos por peso es costo por kg (costo de la línea = cost_unit × weight).
 *
 * NULL = costo desconocido (líneas anteriores al backfill 2026_12_06_100001, o
 * producto sin costo cargado). El reporte de rentabilidad las excluye.
 *
 * DECIMAL(12,2): misma escala que products.price_purchase (DOUBLE(8,2)) y que
 * product_prices.price_purchase, sin el tope de 999999.99 que recorta en
 * silencio con strict=false.
 *
 * Solo esquema; idempotente.
 */
class AddCostUnitToOrderDetailsTable extends Migration
{
    public function up()
    {
        if (Schema::hasColumn('order_details', 'cost_unit')) {
            return;
        }

        Schema::table('order_details', function (Blueprint $table) {
            $table->decimal('cost_unit', 12, 2)->nullable()->after('price_final');
        });
    }

    public function down()
    {
        if (!Schema::hasColumn('order_details', 'cost_unit')) {
            return;
        }

        Schema::table('order_details', function (Blueprint $table) {
            $table->dropColumn('cost_unit');
        });
    }
}
