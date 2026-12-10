<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cierra UNICAMENTE el reparto 3 cambiando deliveries.status de 'finished' a
 * 'closed'. Decision del dueño: cerrarlo por migracion, sin impacto en cuenta
 * corriente, saldos ni stock.
 *
 * Por que no es el cierre de la app:
 * - closeDelivery() (DeliveryService) hace $delivery->update(['status' => 'closed']).
 *   Eso dispara DeliveryObserver::updated, que crea cargos y cobros, los valida,
 *   descarta pendientes y, por AccountEntryObserver, mueve customers.current_balance.
 * - Esta migracion usa SOLO DB::table(): no hay modelos Eloquent, asi que no se
 *   disparan observers. No toca updated_at, orders, delivery_orders, account_entries,
 *   account_entry_payment_methods, customers ni stock. finished_at no se toca.
 * - Usa literales de estado, no enums de la app, para no depender de codigo que cambie.
 *
 * Guarda (todo dentro de una transaccion, con lockForUpdate sobre el reparto).
 * Solo cierra si se cumple TODO:
 * - el reparto con id DELIVERY_ID existe,
 * - su status es 'finished',
 * - su delivery_date es DELIVERY_DATE,
 * - tiene al menos un delivery_orders y TODOS tienen delivery_status 'delivered'.
 * Si algo no coincide, NO hace nada, deja un Log::warning y un mensaje en consola,
 * y NO lanza excepcion: un id que apunte a otro reparto en produccion no debe
 * romper el deploy. Si ya esta 'closed', no hace nada (idempotente).
 * El UPDATE lleva where status = 'finished' para evitar carreras.
 *
 * Corre con el php artisan migrate normal del deploy. Para correrla sola:
 *   php artisan migrate --path=database/migrations/2026_12_09_100000_close_delivery_3_status_only.php
 *
 * Lo que SQLite no puede probar en tests: lockForUpdate (SQLite lo ignora), la
 * ejecucion real contra MariaDB/MySQL, y los triggers de stock de produccion
 * (la migracion no los toca, pero no se pudo verificar que no disparen nada
 * al cambiar deliveries.status).
 */
class CloseDelivery3StatusOnly extends Migration
{
    const DELIVERY_ID = 3;

    const DELIVERY_DATE = '2026-02-23';

    /**
     * @return void
     */
    public function up()
    {
        DB::transaction(function () {
            $delivery = DB::table('deliveries')
                ->where('id', self::DELIVERY_ID)
                ->lockForUpdate()
                ->first();

            if (!$delivery) {
                $this->skip('el reparto ' . self::DELIVERY_ID . ' no existe.');
                return;
            }

            if ($delivery->status === 'closed') {
                return;
            }

            if ($delivery->status !== 'finished') {
                $this->skip("el reparto " . self::DELIVERY_ID . " está en status \"{$delivery->status}\", se espera \"finished\".");
                return;
            }

            if (substr((string) $delivery->delivery_date, 0, 10) !== self::DELIVERY_DATE) {
                $this->skip("el reparto " . self::DELIVERY_ID . " tiene delivery_date {$delivery->delivery_date}, se espera " . self::DELIVERY_DATE . '.');
                return;
            }

            $totalOrders = DB::table('delivery_orders')
                ->where('delivery_id', self::DELIVERY_ID)
                ->count();

            $notDelivered = DB::table('delivery_orders')
                ->where('delivery_id', self::DELIVERY_ID)
                ->where('delivery_status', '!=', 'delivered')
                ->count();

            if ($totalOrders === 0) {
                $this->skip('el reparto ' . self::DELIVERY_ID . ' no tiene pedidos.');
                return;
            }

            if ($notDelivered > 0) {
                $this->skip("el reparto " . self::DELIVERY_ID . " tiene {$notDelivered} pedido(s) sin entregar de {$totalOrders}.");
                return;
            }

            $updated = DB::table('deliveries')
                ->where('id', self::DELIVERY_ID)
                ->where('status', 'finished')
                ->update(['status' => 'closed']);

            if ($updated !== 1) {
                $this->skip('el reparto ' . self::DELIVERY_ID . ' cambió de status mientras se migraba; no se cerró.');
            }
        });
    }

    /**
     * Revierte solo el status a 'finished', y solo si el reparto esta 'closed'.
     *
     * Limitacion: no deshace un cierre hecho por la app (closeDelivery) si
     * alguien cerro el reparto por la app entre up() y down(); ese cierre genero
     * cargos y cobros que este down() no borra. Correrlo inmediatamente despues de up().
     *
     * @return void
     */
    public function down()
    {
        DB::transaction(function () {
            $delivery = DB::table('deliveries')
                ->where('id', self::DELIVERY_ID)
                ->lockForUpdate()
                ->first();

            if (!$delivery || $delivery->status !== 'closed') {
                return;
            }

            DB::table('deliveries')
                ->where('id', self::DELIVERY_ID)
                ->where('status', 'closed')
                ->update(['status' => 'finished']);
        });
    }

    /**
     * Omite la migracion sin fallar: deja constancia en el log y en consola.
     *
     * @param string $reason
     * @return void
     */
    private function skip($reason)
    {
        $message = 'CloseDelivery3StatusOnly: migracion omitida, no se modificó nada. Motivo: ' . $reason;

        Log::warning($message);
        echo $message . PHP_EOL;
    }
}
