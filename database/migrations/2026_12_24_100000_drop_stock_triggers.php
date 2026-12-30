<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Borra los 5 triggers que mantenían products.stock. Esa lógica pasa a código:
 *
 * - tr_update_stock (AFTER INSERT stock_details, stock += NEW.quantity)
 *   -> Stock_details::booted (created) + Product::moveStock.
 * - tr_update_stock_af_order (AFTER INSERT order_details, stock -= NEW.quantity)
 *   -> Order_details::takeStock.
 * - tr_update_stock_af_delete_order (BEFORE DELETE order_details, stock += OLD.quantity)
 *   -> Order_details::returnStock.
 * - tr_set_own_product_af_create_product (BEFORE INSERT products, stock = own ? 0 : -1)
 * - tr_set_own_product_af_update_product (BEFORE UPDATE products, si cambia own_product)
 *   -> Product::booted + Product::resetStockForOwnership.
 *
 * DEPLOY: esta migración y el código nuevo salen juntos. Con los triggers vivos
 * y el código nuevo el stock se mueve dos veces; con los triggers borrados y el
 * código viejo, no se mueve.
 *
 * down() los recrea con la definición de producción, para rollback (junto con
 * volver al código anterior).
 *
 * Solo MySQL/MariaDB: en SQLite (tests) los triggers no existen. El esquema base
 * (database/schema/mysql-schema.sql) tampoco los tiene.
 */
class DropStockTriggers extends Migration
{
    const TRIGGERS = [
        'tr_update_stock',
        'tr_update_stock_af_order',
        'tr_update_stock_af_delete_order',
        'tr_set_own_product_af_create_product',
        'tr_set_own_product_af_update_product',
    ];

    public function up()
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach (self::TRIGGERS as $trigger) {
            DB::unprepared('DROP TRIGGER IF EXISTS `' . $trigger . '`');
        }
    }

    public function down()
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach (self::definitions() as $trigger => $sql) {
            DB::unprepared('DROP TRIGGER IF EXISTS `' . $trigger . '`');
            DB::unprepared($sql);
        }
    }

    /**
     * SQL de los triggers de producción.
     *
     * @return array<string, string>
     */
    public static function definitions(): array
    {
        return [
            'tr_update_stock' => 'CREATE TRIGGER `tr_update_stock` AFTER INSERT ON `stock_details` FOR EACH ROW '
                . 'UPDATE products SET stock = stock + NEW.quantity WHERE products.id = NEW.id_product',
            'tr_update_stock_af_order' => 'CREATE TRIGGER `tr_update_stock_af_order` AFTER INSERT ON `order_details` FOR EACH ROW '
                . 'UPDATE products SET stock = stock - NEW.quantity WHERE products.id = NEW.id_product',
            'tr_update_stock_af_delete_order' => 'CREATE TRIGGER `tr_update_stock_af_delete_order` BEFORE DELETE ON `order_details` FOR EACH ROW '
                . 'UPDATE products SET stock = stock + OLD.quantity WHERE products.id = OLD.id_product',
            'tr_set_own_product_af_create_product' => 'CREATE TRIGGER `tr_set_own_product_af_create_product` BEFORE INSERT ON `products` FOR EACH ROW '
                . 'BEGIN IF NEW.own_product = 1 THEN SET NEW.stock = 0; ELSE SET NEW.stock = -1; END IF; END',
            'tr_set_own_product_af_update_product' => 'CREATE TRIGGER `tr_set_own_product_af_update_product` BEFORE UPDATE ON `products` FOR EACH ROW '
                . 'BEGIN IF NEW.own_product <> OLD.own_product THEN IF NEW.own_product = 1 THEN SET NEW.stock = 0; ELSE SET NEW.stock = -1; END IF; END IF; END',
        ];
    }
}
