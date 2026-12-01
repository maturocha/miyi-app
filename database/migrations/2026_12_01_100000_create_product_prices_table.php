<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historial de precios de producto: una fila cada vez que cambian el costo base,
 * los porcentajes o los precios de venta (ProductObserver), más las filas del
 * backfill (2026_12_01_100003).
 *
 * Sin claves foráneas a propósito: el esquema base (products, users,
 * stock_details) no está versionado y no se puede garantizar que los tipos de
 * las columnas coincidan en producción; una FK con tipo distinto haría fallar
 * la migración en el deploy.
 */
class CreateProductPricesTable extends Migration
{
    public function up()
    {
        Schema::create('product_prices', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('id_product');
            // Costo base (products.price_purchase y stock_details.price_purchase son DOUBLE(8,2)).
            $table->decimal('price_purchase', 12, 2)->default(0);
            $table->decimal('percentage_min', 5, 2)->default(0);
            $table->decimal('percentage_may', 5, 2)->default(0);
            $table->decimal('price_min', 12, 2)->default(0);
            $table->decimal('price_unit', 12, 2)->default(0);
            $table->dateTime('valid_from');
            // stock_in | manual_edit | backfill
            $table->string('source', 20);
            // true en las filas históricas del backfill (precios de venta calculados
            // con los porcentajes actuales; los de ese momento no se guardaron).
            $table->boolean('is_approximate')->default(false);
            $table->unsignedInteger('id_user')->nullable();
            $table->unsignedInteger('id_stock_detail')->nullable();
            $table->timestamps();

            $table->index(['id_product', 'valid_from']);
            $table->index('id_stock_detail');
        });
    }

    public function down()
    {
        Schema::dropIfExists('product_prices');
    }
}
