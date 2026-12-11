<?php

namespace App\Services;

use App\Models\AccountEntry;
use App\Models\Delivery;
use App\Models\Enums\AccountEntryDirection;
use App\Models\Enums\AccountEntryValidationStatus;
use App\Models\Enums\DeliveryOrderStatus;
use Illuminate\Support\Facades\DB;

/**
 * Saldo previo de los clientes de un reparto: lo que el cliente debía (o tenía a
 * favor) justo antes de que el reparto empezara a mover su cuenta corriente.
 *
 * Definición: suma de los movimientos `validated` del cliente con
 * occurred_at < corte del reparto (DeliveryLedgerService::occurredAtFor), excluyendo
 * los movimientos del propio reparto:
 *   - cargos `orders` de sus pedidos entregados,
 *   - cobros `delivery_orders` de sus filas de pedido,
 *   - cobros extra `delivery` con source_id = reparto.
 *
 * Signo igual al de customers.current_balance (débito +monto, crédito −monto; positivo = deuda).
 * Se calcula en lote: una sola query agrupada por customer_id para todos los clientes del reparto.
 */
class DeliveryPreviousBalanceService
{
    /**
     * Setea `previous_balance` (float, 2 decimales) en el cliente de cada
     * `deliveryOrders.order` del reparto. Requiere `deliveryOrders.order.customer` cargado.
     *
     * @param Delivery $delivery
     * @return void
     */
    public function attachToDelivery(Delivery $delivery): void
    {
        $customers = [];
        foreach ($delivery->deliveryOrders as $deliveryOrder) {
            $customer = $deliveryOrder->order ? $deliveryOrder->order->customer : null;
            if ($customer) {
                $customers[] = $customer;
            }
        }
        if (empty($customers)) {
            return;
        }

        $previous = $this->forCustomers($delivery, array_map(function ($customer) {
            return (int) $customer->id;
        }, $customers));

        foreach ($customers as $customer) {
            $customer->setAttribute('previous_balance', $previous[(int) $customer->id]);
        }
    }

    /**
     * Saldo previo por cliente: [customer_id => float]. Clientes sin movimientos previos => 0.0.
     *
     * @param Delivery $delivery con deliveryOrders cargados (y order.id_customer)
     * @param int[] $customerIds
     * @return array<int, float>
     */
    public function forCustomers(Delivery $delivery, array $customerIds): array
    {
        $customerIds = array_values(array_unique(array_map('intval', $customerIds)));
        $result = array_fill_keys($customerIds, 0.0);
        if (empty($customerIds)) {
            return $result;
        }

        $cutoff = DeliveryLedgerService::occurredAtFor($delivery)->toDateTimeString();

        // Pedidos entregados en ESTE reparto (sus cargos son del reparto) y filas de pedido del reparto.
        $deliveredOrderIds = [];
        $deliveryOrderIds = [];
        foreach ($delivery->deliveryOrders as $deliveryOrder) {
            $deliveryOrderIds[] = (int) $deliveryOrder->id;
            if ($deliveryOrder->delivery_status === DeliveryOrderStatus::DELIVERED) {
                $deliveredOrderIds[] = (int) $deliveryOrder->order_id;
            }
        }

        $rows = AccountEntry::query()
            ->select('customer_id', DB::raw(
                'SUM(CASE WHEN direction = \'' . AccountEntryDirection::DEBIT . '\' THEN amount ELSE -amount END) AS balance'
            ))
            ->whereIn('customer_id', $customerIds)
            ->where('validation_status', AccountEntryValidationStatus::VALIDATED)
            ->where('occurred_at', '<', $cutoff)
            ->where(function ($q) use ($delivery) {
                // NOT (source_type = 'delivery' AND source_id = reparto)
                $q->where('source_type', '<>', 'delivery')
                    ->orWhere('source_id', '<>', (int) $delivery->id);
            })
            ->where(function ($q) use ($deliveryOrderIds) {
                // NOT (source_type = 'delivery_orders' AND source_id IN filas del reparto)
                $q->where('source_type', '<>', 'delivery_orders')
                    ->orWhereNotIn('source_id', $deliveryOrderIds);
            })
            ->where(function ($q) use ($deliveredOrderIds) {
                // NOT (source_type = 'orders' AND source_id IN pedidos entregados en el reparto)
                $q->where('source_type', '<>', 'orders')
                    ->orWhereNotIn('source_id', $deliveredOrderIds);
            })
            ->groupBy('customer_id')
            ->get();

        foreach ($rows as $row) {
            // + 0.0: evita -0.0 cuando el saldo neto es cero.
            $result[(int) $row->customer_id] = round((float) $row->balance, 2) + 0.0;
        }

        return $result;
    }
}
