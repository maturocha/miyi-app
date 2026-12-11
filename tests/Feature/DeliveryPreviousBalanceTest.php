<?php

namespace Tests\Feature;

use App\Models\AccountEntry;
use App\Models\Delivery;
use App\Models\Enums\AccountEntryDirection;
use App\Models\Enums\AccountEntryType;
use App\Models\Enums\AccountEntryValidationStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * GET /api/v1/deliveries/{id} expone order.customer.previous_balance: el saldo
 * del cliente antes del reparto (movimientos validated con occurred_at < corte,
 * sin los del propio reparto). Ver Delivery::previousBalancesByCustomer.
 */
class DeliveryPreviousBalanceTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $owner;

    /** @var int */
    private $customerA;

    /** @var int */
    private $customerB;

    /** @var int */
    private $customerC;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildDeliverySchema();
        $this->buildOrderLinesSchema();
        $this->buildOrderCostSchema();

        $admin = $this->createUser(1);
        $this->actingAs(User::findOrFail($admin), 'api');
        $this->owner = $this->createUser(2);

        // A: debe 150 antes del reparto (cargo 200 - cobro 50).
        $this->customerA = $this->createCustomer('Cliente A');
        $this->manualEntry($this->customerA, 'charge', '200.00', '2026-02-01 10:00:00');
        $this->manualEntry($this->customerA, 'payment', '50.00', '2026-02-05 10:00:00');
        // B: sin movimientos.
        $this->customerB = $this->createCustomer('Cliente B');
        // C: a favor 30 antes del reparto.
        $this->customerC = $this->createCustomer('Cliente C');
        $this->manualEntry($this->customerC, 'payment', '30.00', '2026-02-03 10:00:00');
    }

    private function manualEntry(int $customerId, string $type, string $amount, string $occurredAt, string $status = AccountEntryValidationStatus::VALIDATED): AccountEntry
    {
        $direction = $type === 'charge' ? AccountEntryDirection::DEBIT : AccountEntryDirection::CREDIT;

        return AccountEntry::create([
            'customer_id' => $customerId,
            'type' => $type,
            'direction' => $direction,
            'amount' => $amount,
            'occurred_at' => $occurredAt,
            'source_type' => 'manual',
            'validation_status' => $status,
            'created_by_user_id' => null,
        ]);
    }

    private function makeDelivery(string $deliveryDate): int
    {
        return (int) DB::table('deliveries')->insertGetId([
            'delivery_date' => $deliveryDate,
            'status' => 'not_started',
            'owner_user_id' => $this->owner,
            'expenses_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Pedido + su fila en el reparto. Devuelve el id de delivery_orders. */
    private function addOrder(int $deliveryId, int $customerId, string $total, string $deliveryStatus = 'delivered', string $collected = '0.00'): int
    {
        $orderId = (int) DB::table('orders')->insertGetId([
            'id_customer' => $customerId,
            'id_user' => $this->owner,
            'date' => '2026-02-10',
            'status' => 'delivered',
            'total' => $total,
            'discount' => 0,
            'delivery_cost' => 0,
            'total_bruto' => (float) $total,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::table('delivery_orders')->insertGetId([
            'delivery_id' => $deliveryId,
            'order_id' => $orderId,
            'sequence' => 1,
            'delivery_status' => $deliveryStatus,
            'collected_amount' => $collected,
            'payment_method' => 'cash',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function setStatus(int $deliveryId, string $status): void
    {
        Delivery::findOrFail($deliveryId)->update(['status' => $status]);
    }

    /** Respuesta de GET /deliveries/{id}: [customer_id => ['previous' => x, 'current' => y]]. */
    private function showBalances(int $deliveryId): array
    {
        $response = $this->getJson('/api/v1/deliveries/'.$deliveryId);
        $response->assertOk();

        $out = [];
        foreach ($response->json('data.orders') as $row) {
            $customer = $row['order']['customer'];
            $this->assertArrayHasKey('previous_balance', $customer, 'order.customer trae previous_balance');
            $this->assertIsNumeric($customer['previous_balance']);
            $out[$customer['id']] = [
                'previous' => (float) $customer['previous_balance'],
                'current' => (float) $customer['current_balance'],
            ];
        }

        return $out;
    }

    /**
     * Reparto del caso base: A entrega 100 (cobrado) + 40, C entrega 60, B tiene
     * un pedido fallido. Previos esperados: A 150, B 0, C -30.
     */
    private function baseDelivery(): int
    {
        $deliveryId = $this->makeDelivery('2026-02-10');
        $this->addOrder($deliveryId, $this->customerA, '100.00', 'delivered', '100.00');
        $this->addOrder($deliveryId, $this->customerA, '40.00');
        $this->addOrder($deliveryId, $this->customerC, '60.00');
        $this->addOrder($deliveryId, $this->customerB, '80.00', 'failed');

        return $deliveryId;
    }

    private function assertPrevious(array $balances, array $expected, string $message): void
    {
        foreach ($expected as $customerId => $previous) {
            $this->assertArrayHasKey($customerId, $balances, $message);
            $this->assertEquals($previous, $balances[$customerId]['previous'], $message.' (cliente '.$customerId.')');
        }
    }

    public function test_reparto_en_curso_previous_balance_es_el_saldo_actual(): void
    {
        $deliveryId = $this->baseDelivery();
        $this->setStatus($deliveryId, 'in_progress');

        $balances = $this->showBalances($deliveryId);

        $this->assertPrevious($balances, [
            $this->customerA => 150.0,
            $this->customerB => 0.0,
            $this->customerC => -30.0,
        ], 'en curso');
        foreach ($balances as $customerId => $b) {
            $this->assertEquals($b['current'], $b['previous'], 'en curso: previous = current (cliente '.$customerId.')');
        }
    }

    public function test_reparto_cerrado_da_el_mismo_previous_balance_que_antes_de_cerrar(): void
    {
        $deliveryId = $this->baseDelivery();
        $this->setStatus($deliveryId, 'in_progress');
        $this->setStatus($deliveryId, 'finished');
        $finished = $this->showBalances($deliveryId);

        $this->setStatus($deliveryId, 'closed');
        $closed = $this->showBalances($deliveryId);

        $this->assertPrevious($closed, [
            $this->customerA => 150.0,
            $this->customerB => 0.0,
            $this->customerC => -30.0,
        ], 'cerrado');
        foreach ($finished as $customerId => $b) {
            $this->assertEquals($b['previous'], $closed[$customerId]['previous'], 'mismo previous antes y después de cerrar (cliente '.$customerId.')');
        }
        // El saldo actual sí cambió al cerrar (cargos y cobros impactaron).
        $this->assertEquals(190.0, $closed[$this->customerA]['current']);
    }

    public function test_cargo_del_reparto_mas_cobro_manual_posterior_da_previous_cero(): void
    {
        // Cliente sin historial: cargo 100 del reparto (sin cobro) y cobro manual 50 posterior.
        $deliveryId = $this->makeDelivery('2026-02-10');
        $this->addOrder($deliveryId, $this->customerB, '100.00');
        $this->setStatus($deliveryId, 'in_progress');
        $this->setStatus($deliveryId, 'finished');
        $this->setStatus($deliveryId, 'closed');

        $this->manualEntry($this->customerB, 'payment', '50.00', '2026-02-20 10:00:00');

        $balances = $this->showBalances($deliveryId);

        $this->assertEquals(0.0, $balances[$this->customerB]['previous'], 'cargo del reparto + cobro posterior');
        $this->assertEquals(50.0, $balances[$this->customerB]['current'], 'el cobro posterior sí impacta el saldo actual');
    }

    public function test_cobro_extra_del_mismo_reparto_no_entra_en_previous(): void
    {
        $deliveryId = $this->baseDelivery();
        // Cobro extra del reparto con fecha anterior al corte: se excluye por ser del propio reparto.
        AccountEntry::create([
            'customer_id' => $this->customerA,
            'type' => AccountEntryType::PAYMENT,
            'direction' => AccountEntryDirection::CREDIT,
            'amount' => '25.00',
            'occurred_at' => '2026-02-10 09:00:00',
            'source_type' => 'delivery',
            'source_id' => $deliveryId,
            'validation_status' => AccountEntryValidationStatus::PENDING,
            'created_by_user_id' => null,
        ]);
        $this->setStatus($deliveryId, 'in_progress');
        $this->setStatus($deliveryId, 'finished');
        $this->setStatus($deliveryId, 'closed');

        $balances = $this->showBalances($deliveryId);

        $this->assertPrevious($balances, [$this->customerA => 150.0], 'cobro extra del propio reparto');
        $this->assertEquals(165.0, $balances[$this->customerA]['current'], 'el cobro extra sí impactó al cerrar (150 + 40 - 25)');
    }

    public function test_cobro_extra_de_otro_reparto_si_entra_en_previous(): void
    {
        // Cobro extra de un reparto anterior (cerrado antes): forma parte del saldo previo.
        $earlier = $this->makeDelivery('2026-02-04');
        AccountEntry::create([
            'customer_id' => $this->customerA,
            'type' => AccountEntryType::PAYMENT,
            'direction' => AccountEntryDirection::CREDIT,
            'amount' => '20.00',
            'occurred_at' => '2026-02-04 12:00:00',
            'source_type' => 'delivery',
            'source_id' => $earlier,
            'validation_status' => AccountEntryValidationStatus::VALIDATED,
            'created_by_user_id' => null,
        ]);

        $deliveryId = $this->baseDelivery();
        $this->setStatus($deliveryId, 'in_progress');

        $balances = $this->showBalances($deliveryId);

        $this->assertPrevious($balances, [$this->customerA => 130.0], 'cobro extra de otro reparto');
    }

    public function test_cliente_sin_movimientos_previos_da_cero_y_varios_clientes_en_lote(): void
    {
        $deliveryId = $this->baseDelivery();
        $this->setStatus($deliveryId, 'in_progress');

        $balances = $this->showBalances($deliveryId);

        $this->assertCount(3, $balances, 'un bloque por cliente con pedido en el reparto');
        $this->assertEquals(0.0, $balances[$this->customerB]['previous']);
        $this->assertEquals(0.0, $balances[$this->customerB]['current']);
    }

    public function test_previous_balance_se_calcula_en_una_sola_query_agrupada(): void
    {
        $deliveryId = $this->baseDelivery();
        $this->setStatus($deliveryId, 'in_progress');

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            if (stripos($query->sql, 'sum(') !== false && stripos($query->sql, 'validation_status') !== false) {
                $queries[] = $query->sql;
            }
        });

        $this->getJson('/api/v1/deliveries/'.$deliveryId)->assertOk();

        $this->assertCount(1, $queries, 'una sola query de saldo previo para todos los clientes');
        $this->assertStringContainsString('group by', strtolower($queries[0]));
    }
}
