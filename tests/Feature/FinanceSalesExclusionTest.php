<?php

namespace Tests\Feature;

use App\Models\Enums\AccountEntryDirection;
use App\Models\User;
use App\Services\FinanceDashboardService;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * KPIs de finanzas (GET /api/v1/finance/dashboard): las ventas (orders.total)
 * excluyen pedidos con status cancelled y failed. Los demás estados cuentan.
 * Las cobranzas (account_entries) no cambian con el estado del pedido.
 *
 * Cubre computeAggregates (kpis), buildSeries (series), breakdownByZone
 * (breakdowns.by_zone), topCustomers (top_customers) y buildRecaudacionesRows
 * (recaudaciones_rows) por el endpoint. buildTableRows no tiene llamadores
 * (código muerto): se prueba por reflexión.
 *
 * SQLite no prueba: el tipo real de orders.status en MariaDB (acá es string NOT
 * NULL con default; el NULL del filtro no se puede insertar en este esquema) ni
 * el plan de ejecución con orders_status_idx.
 */
class FinanceSalesExclusionTest extends TestCase
{
    use BuildsLedgerSchema;

    private const PERIODO_DESDE = '2026-11-01';
    private const PERIODO_HASTA = '2026-11-30';

    /** Estados que cuentan como venta (todos menos cancelled y failed). */
    private const ESTADOS_QUE_CUENTAN = [
        'in_process', 'ready_to_ship', 'assigned_to_delivery', 'in_preparation', 'out_for_delivery', 'delivered',
    ];

    /** @var int */
    private $zoneNorte;

    /** @var int */
    private $zoneSur;

    /** @var int */
    private $clienteNorte;

    /** @var int */
    private $clienteSur;

    /** @var int */
    private $repartidor;

    /** @var int */
    private $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildDeliverySchema();
        $this->buildOrderLinesSchema();
        $this->buildStockSchema();
        $this->buildOrderCostSchema();

        $this->zoneNorte = (int) DB::table('zones')->insertGetId(['name' => 'Norte']);
        $this->zoneSur = (int) DB::table('zones')->insertGetId(['name' => 'Sur']);
        $nbNorte = (int) DB::table('neighborhoods')->insertGetId(['name' => 'Barrio N', 'id_zone' => $this->zoneNorte]);
        $nbSur = (int) DB::table('neighborhoods')->insertGetId(['name' => 'Barrio S', 'id_zone' => $this->zoneSur]);

        $this->clienteNorte = $this->createCustomerIn($nbNorte, 'Cliente Norte');
        $this->clienteSur = $this->createCustomerIn($nbSur, 'Cliente Sur');
        $this->repartidor = $this->createUser(2);
        $this->producto = (int) DB::table('products')->insertGetId(['name' => 'Yerba', 'type_product' => 'u']);
    }

    private function createCustomerIn(int $neighborhoodId, string $name): int
    {
        return (int) DB::table('customers')->insertGetId([
            'name' => $name,
            'address' => 'Calle 1',
            'cellphone' => '000',
            'id_neighborhood' => $neighborhoodId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function order(float $total, string $status, string $date, int $customerId, ?int $deliveryId = null): int
    {
        $orderId = (int) DB::table('orders')->insertGetId([
            'id_customer' => $customerId,
            'id_user' => $this->repartidor,
            'date' => $date,
            'status' => $status,
            'total' => $total,
            'discount' => 0,
            'delivery_cost' => 0,
        ]);
        DB::table('order_details')->insert([
            'id_order' => $orderId,
            'id_product' => $this->producto,
            'quantity' => 1,
            'price_unit' => $total,
            'price_final' => $total,
            'discount' => 0,
        ]);

        return $orderId;
    }

    /** Cobranza (payment/credit) validada, con o sin pedido asociado. */
    private function cobranza(int $customerId, string $amount, string $occurredAt): void
    {
        $this->createEntry($customerId, AccountEntryDirection::CREDIT, $amount, $occurredAt);
    }

    private function dashboard(array $extra = [])
    {
        $this->actingAs(User::findOrFail($this->createUser(1)), 'api');

        return $this->getJson('/api/v1/finance/dashboard?'.http_build_query(array_merge([
            'date_from' => self::PERIODO_DESDE,
            'date_to' => self::PERIODO_HASTA,
        ], $extra)))->assertOk()->json();
    }

    /**
     * Noviembre: un pedido por cada estado (Norte, 100 c/u), más cancelled y failed
     * grandes que no deben contar, y un Sur entregado y uno cancelado.
     */
    private function seedMixedStatuses(): void
    {
        $dia = '2026-11-10';
        foreach (self::ESTADOS_QUE_CUENTAN as $estado) {
            $this->order(100, $estado, $dia, $this->clienteNorte);
        }
        $this->order(10000, 'failed', $dia, $this->clienteNorte);
        $this->order(20000, 'cancelled', $dia, $this->clienteNorte);
        $this->order(700, 'delivered', $dia, $this->clienteSur);
        $this->order(5000, 'cancelled', $dia, $this->clienteSur);
    }

    public function test_sales_exclude_cancelled_and_failed_in_kpis(): void
    {
        $this->seedMixedStatuses();

        $json = $this->dashboard();

        // Norte: 6 × 100 = 600; Sur: 700. Total 1300, 7 pedidos.
        $this->assertEquals(1300.0, $json['kpis']['sold_total']['value']);
        $this->assertSame(7, $json['kpis']['orders_count']['value']);
    }

    public function test_each_status_counts_on_its_own(): void
    {
        // Un pedido de 100 por día, un estado por día: cada uno cuenta o no según su estado.
        $estados = array_merge(self::ESTADOS_QUE_CUENTAN, ['failed', 'cancelled']);
        $dia = 1;
        foreach ($estados as $estado) {
            $fecha = sprintf('2026-11-%02d', $dia++);
            $this->order(100, $estado, $fecha, $this->clienteNorte);
            $json = $this->dashboard(['date_from' => $fecha, 'date_to' => $fecha]);

            $esperado = in_array($estado, self::ESTADOS_QUE_CUENTAN, true) ? 100.0 : 0.0;
            $this->assertEquals($esperado, $json['kpis']['sold_total']['value'], "estado $estado");
            $this->assertSame($esperado > 0 ? 1 : 0, $json['kpis']['orders_count']['value'], "estado $estado");
        }
    }

    public function test_series_sold_excludes_cancelled_and_failed(): void
    {
        $this->seedMixedStatuses();

        $json = $this->dashboard(['date_from' => '2026-11-10', 'date_to' => '2026-11-10']);

        $this->assertCount(1, $json['series']['daily_sales_vs_collections']);
        $this->assertEquals(1300.0, $json['series']['daily_sales_vs_collections'][0]['sold']);
    }

    public function test_by_zone_sold_excludes_cancelled_and_failed(): void
    {
        $this->seedMixedStatuses();
        $this->cobranza($this->clienteNorte, '250', '2026-11-12 09:00:00');

        $json = $this->dashboard();
        $zonas = [];
        foreach ($json['breakdowns']['by_zone'] as $z) {
            $zonas[$z['zone_id']] = $z;
        }

        $this->assertEquals(600.0, $zonas[$this->zoneNorte]['sold_total']);
        $this->assertSame(6, $zonas[$this->zoneNorte]['orders_count']);
        $this->assertEquals(700.0, $zonas[$this->zoneSur]['sold_total']);
        $this->assertSame(1, $zonas[$this->zoneSur]['orders_count']);
        // Pendiente = ventas (sin cancelados) − cobrado.
        $this->assertEquals(350.0, $zonas[$this->zoneNorte]['pending_total']);
    }

    public function test_top_customers_sold_excludes_cancelled_and_failed(): void
    {
        $this->seedMixedStatuses();

        $json = $this->dashboard();
        $clientes = [];
        foreach ($json['top_customers'] as $c) {
            $clientes[$c['customer_id']] = $c;
        }

        $this->assertEquals(600.0, $clientes[$this->clienteNorte]['sold_total']);
        $this->assertSame(6, $clientes[$this->clienteNorte]['orders_count']);
        $this->assertEquals(700.0, $clientes[$this->clienteSur]['sold_total']);
        $this->assertSame(1, $clientes[$this->clienteSur]['orders_count']);
    }

    public function test_recaudaciones_rows_exclude_cancelled_and_failed(): void
    {
        $this->seedMixedStatuses();

        $json = $this->dashboard();
        $totales = [];
        foreach ($json['recaudaciones_rows'] as $r) {
            $totales[$r['zone_id']] = $r['total'];
        }

        $this->assertEquals(600.0, (float) $totales[$this->zoneNorte]);
        $this->assertEquals(700.0, (float) $totales[$this->zoneSur]);
    }

    public function test_table_rows_sold_excludes_cancelled_and_failed_and_collections_do_not_change(): void
    {
        // buildTableRows no tiene llamadores (código muerto): se prueba por reflexión.
        $dia = '2026-11-10';
        $entrega = (int) DB::table('deliveries')->insertGetId([
            'delivery_date' => $dia,
            'owner_user_id' => $this->repartidor,
            'status' => 'finished',
            'expenses_amount' => 0,
        ]);

        $this->seedMixedStatuses();
        // Todos los pedidos del día se asocian al reparto (incluidos cancelados y fallidos).
        $pedidos = DB::table('orders')->pluck('id')->all();
        $doIds = [];
        foreach ($pedidos as $orderId) {
            $doIds[$orderId] = (int) DB::table('delivery_orders')->insertGetId([
                'delivery_id' => $entrega,
                'order_id' => $orderId,
                'delivery_status' => 'delivered',
            ]);
        }

        // Cobranza ligada al reparto de un pedido cancelado: sigue contando como cobranza.
        $cancelado = DB::table('orders')->where('status', 'cancelled')->where('id_customer', $this->clienteNorte)->value('id');
        DB::table('account_entries')->insert([
            'customer_id' => $this->clienteNorte,
            'type' => 'payment',
            'direction' => AccountEntryDirection::CREDIT,
            'amount' => '300',
            'occurred_at' => '2026-11-10 12:00:00',
            'source_type' => 'delivery_orders',
            'source_id' => $doIds[$cancelado],
            'validation_status' => 'validated',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(FinanceDashboardService::class);
        $metodo = new ReflectionMethod($service, 'buildTableRows');
        $metodo->setAccessible(true);
        $rows = $metodo->invoke($service, [], self::PERIODO_DESDE, self::PERIODO_HASTA);

        $porZona = [];
        foreach ($rows as $r) {
            $porZona[(int) $r['zone_id']] = $r;
        }
        $this->assertCount(2, $porZona);
        $this->assertEquals(600.0, $porZona[$this->zoneNorte]['sold_total']);
        $this->assertSame(6, $porZona[$this->zoneNorte]['orders_count']);
        // La cobranza no depende del estado del pedido.
        $this->assertEquals(300.0, $porZona[$this->zoneNorte]['collected_total']);
        $this->assertEquals(700.0, $porZona[$this->zoneSur]['sold_total']);
    }

    public function test_collections_do_not_change_with_cancelled_or_failed_orders(): void
    {
        $this->cobranza($this->clienteNorte, '600', '2026-11-05 10:00:00');
        $this->cobranza($this->clienteNorte, '300', '2026-11-20 16:30:00');

        $sinPedidosExcluidos = $this->dashboard();

        // Mismas cobranzas, más pedidos cancelados y fallidos que no suman ventas.
        $this->order(20000, 'cancelled', '2026-11-05', $this->clienteNorte);
        $this->order(10000, 'failed', '2026-11-20', $this->clienteNorte);
        $conPedidosExcluidos = $this->dashboard();

        $this->assertEquals(900.0, $sinPedidosExcluidos['kpis']['collected_total']['value']);
        $this->assertEquals(900.0, $conPedidosExcluidos['kpis']['collected_total']['value']);
        $this->assertEquals($sinPedidosExcluidos['kpis']['collected_total'], $conPedidosExcluidos['kpis']['collected_total']);

        $cobrosPorDia = function (array $json) {
            return array_column($json['series']['daily_sales_vs_collections'], 'collected', 'date');
        };
        $this->assertEquals($cobrosPorDia($sinPedidosExcluidos), $cobrosPorDia($conPedidosExcluidos));

        $cobradoPorZona = function (array $json) {
            $out = [];
            foreach ($json['breakdowns']['by_zone'] as $z) {
                $out[$z['zone_id']] = $z['collected_total'];
            }

            return $out;
        };
        $this->assertEquals($cobradoPorZona($sinPedidosExcluidos), $cobradoPorZona($conPedidosExcluidos));
        $this->assertEquals(900.0, $cobradoPorZona($conPedidosExcluidos)[$this->zoneNorte]);
    }
}
