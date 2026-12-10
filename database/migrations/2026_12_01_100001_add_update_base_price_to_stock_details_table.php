<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * stock_details.update_base_price: si esa línea de ingreso movió el costo base y
 * los precios de venta del producto (true) o solo registró el costo real de la
 * compra (false). Lo escribe StockEntryService.
 *
 * Nullable y sin default: las líneas anteriores quedan en NULL = "desconocido"
 * (las movía el trigger tr_update_purchase_price_af_stock cuando costo > 0, pero
 * no se sabe desde cuándo existía el trigger).
 */
class AddUpdateBasePriceToStockDetailsTable extends Migration
{
    public function up()
    {
        Schema::table('stock_details', function (Blueprint $table) {
            $table->boolean('update_base_price')->nullable();
        });
    }

    public function down()
    {
        Schema::table('stock_details', function (Blueprint $table) {
            $table->dropColumn('update_base_price');
        });
    }
}
