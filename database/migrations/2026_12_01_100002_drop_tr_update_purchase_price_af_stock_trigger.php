<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Borra SOLO el trigger tr_update_purchase_price_af_stock (al insertar en
 * stock_details con costo > 0 copiaba el costo a products y recalculaba
 * price_min/price_unit). Esa lógica pasa a App\Services\ProductPriceService,
 * llamada desde App\Services\StockEntryService.
 *
 * tr_update_stock (suma de cantidad a products.stock) y los triggers de pedidos
 * NO se tocan.
 *
 * DEPLOY: esta migración y el código nuevo tienen que salir juntos. Con el
 * trigger vivo y el código nuevo, el precio se escribe dos veces (y el check
 * update_base_price=false no sirve: el trigger lo pisa). Con el trigger borrado
 * y el código viejo, la carga de stock deja de actualizar el precio.
 *
 * Solo MySQL/MariaDB: en SQLite (tests) el trigger no existe.
 */
class DropTrUpdatePurchasePriceAfStockTrigger extends Migration
{
    public function up()
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS `tr_update_purchase_price_af_stock`');
    }

    public function down()
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // SQL original del trigger, sin cambios.
        DB::unprepared('DROP TRIGGER IF EXISTS `tr_update_purchase_price_af_stock`');
        DB::unprepared('CREATE TRIGGER `tr_update_purchase_price_af_stock` AFTER INSERT ON `stock_details` FOR EACH ROW BEGIN DECLARE p_may FLOAT(4,2) DEFAULT 0; DECLARE p_min FLOAT(4,2) DEFAULT 0; IF (NEW.price_purchase > 0) THEN SELECT percentage_may from products where products.id = NEW.id_product INTO p_may; SELECT percentage_min from products where products.id = NEW.id_product INTO p_min; UPDATE products SET price_purchase=NEW.price_purchase, price_min=NEW.price_purchase + ((NEW.price_purchase * p_min)/100), price_unit=NEW.price_purchase + ((NEW.price_purchase * p_may)/100) WHERE products.id = NEW.id_product; END IF; END');
    }
}
