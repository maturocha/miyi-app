<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * GET /api/v1/reports/profitability: rentabilidad por producto con el costo
 * guardado en cada línea (order_details.cost_unit).
 *
 * SQLite no prueba: la aritmética DOUBLE de MariaDB en price_final (los
 * importes se redondean a 2 decimales en PHP) ni el plan de ejecución con los
 * índices reales (orders_status_idx, orders_date_id_idx).
 */
class ProfitabilityReportTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $customerId;

    /** @var int */
    private $almacen;

    /** @var int */
    private $fiambreria;

    /** @var int */
    private $yerba;

    /** @var int */
    private $queso;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildDeliverySchema();
        $this->buildOrderLinesSchema();
        $this->buildStockSchema();
        $this->buildOrderCostSchema();

        $this->customerId = $this->createCustomer();
        $this->almacen = (int) DB::table('categories')->insertGetId(['name' => 'Almacén']);
        $this->fiambreria = (int) DB::table('categories')->insertGetId(['name' => 'Fiambrería']);
        $this->yerba = (int) DB::table('products')->insertGetId(['name' => 'Yerba', 'type_product' => 'u', 'id_category' => $this->almacen]);
        $this->queso = (int) DB::table('products')->insertGetId(['name' => 'Queso', 'type_product' => 'w', 'id_category' => $this->fiambreria]);
    }

    private function order(string $date, string $status = 'delivered', float $discount = 0, float $deliveryCost = 2000): int
    {
        return (int) DB::table('orders')->insertGetId([
            'id_customer' => $this->customerId,
            'date' => $date,
            'status' => $status,
            'discount' => $discount,
            'delivery_cost' => $deliveryCost,
        ]);
    }

    private function line(int $orderId, int $productId, float $quantity, float $priceFinal, ?float $costUnit, ?float $weight = null): void
    {
        DB::table('order_details')->insert([
            'id_order' => $orderId,
            'id_product' => $productId,
            'quantity' => $quantity,
            'weight' => $weight,
            'price_unit' => 0,
            'price_final' => $priceFinal,
            'discount' => 0,
            'cost_unit' => $costUnit,
        ]);
    }

    /**
     * Noviembre: dos pedidos entregados (uno con 10 % de descuento general),
     * una línea sin costo, y pedidos que no cuentan (no entregado, fuera de rango).
     */
    private function seedNovember(): void
    {
        $o1 = $this->order('2026-11-10', 'delivered', 10);
        $this->line($o1, $this->yerba, 10, 12000, 1000);
        $this->line($o1, $this->queso, 1, 5000, 1200, 2.5);

        $o2 = $this->order('2026-11-30');
        $this->line($o2, $this->yerba, 5, 6000, 1000);
        $this->line($o2, $this->yerba, 1, 1200, null);

        $this->line($this->order('2026-11-15', 'out_for_delivery'), $this->yerba, 3, 3600, 1000);
        $this->line($this->order('2026-11-16', 'cancelled'), $this->yerba, 3, 3600, 1000);
        $this->line($this->order('2026-12-01'), $this->yerba, 3, 3600, 1000);
        $this->line($this->order('2026-10-31'), $this->yerba, 3, 3600, 1000);
    }

    private function report(array $params, int $roleId = 1)
    {
        $this->actingAs(User::findOrFail($this->createUser($roleId)), 'api');

        return $this->getJson('/api/v1/reports/profitability?'.http_build_query($params));
    }

    public function test_report_by_product_with_prorated_order_discount(): void
    {
        $this->seedNovember();

        $json = $this->report(['from' => '2026-11-01', 'to' => '2026-11-30'])->assertOk()->json();

        $this->assertSame([
            'from' => '2026-11-01', 'to' => '2026-11-30', 'id_product' => null, 'id_category' => null,
            'order_status' => 'delivered',
        ], $json['meta']);

        // Yerba: 12000 × 0.9 + 6000 = 16800; costo 1000 × 15 = 15000.
        $this->assertEquals([
            'id_product' => $this->yerba, 'product_name' => 'Yerba', 'type_product' => 'u', 'unit' => 'u',
            'id_category' => $this->almacen, 'category' => 'Almacén', 'lines' => 2, 'quantity' => 15.0,
            'revenue' => 16800.0, 'cost' => 15000.0, 'margin' => 1800.0, 'margin_pct' => 10.71,
        ], $json['products'][0]);
        // Queso por peso: cantidad en kg (2.5), ingreso 5000 × 0.9, costo 1200 × 2.5.
        $this->assertEquals([
            'id_product' => $this->queso, 'product_name' => 'Queso', 'type_product' => 'w', 'unit' => 'kg',
            'id_category' => $this->fiambreria, 'category' => 'Fiambrería', 'lines' => 1, 'quantity' => 2.5,
            'revenue' => 4500.0, 'cost' => 3000.0, 'margin' => 1500.0, 'margin_pct' => 33.33,
        ], $json['products'][1]);
        $this->assertCount(2, $json['products']);

        // El envío (2000 por pedido) no entra.
        $this->assertEquals(['lines' => 3, 'revenue' => 21300.0, 'cost' => 18000.0, 'margin' => 3300.0, 'margin_pct' => 15.49], $json['totals']);
        $this->assertEquals(['lines_without_cost' => 1, 'revenue' => 1200.0], $json['excluded']);
    }

    public function test_filter_by_product(): void
    {
        $this->seedNovember();

        $json = $this->report(['from' => '2026-11-01', 'to' => '2026-11-30', 'id_product' => $this->queso])->assertOk()->json();

        $this->assertSame([$this->queso], array_column($json['products'], 'id_product'));
        $this->assertEquals(['lines' => 1, 'revenue' => 4500.0, 'cost' => 3000.0, 'margin' => 1500.0, 'margin_pct' => 33.33], $json['totals']);
        $this->assertEquals(['lines_without_cost' => 0, 'revenue' => 0.0], $json['excluded']);
        $this->assertSame($this->queso, $json['meta']['id_product']);
    }

    public function test_filter_by_category(): void
    {
        $this->seedNovember();

        $json = $this->report(['from' => '2026-11-01', 'to' => '2026-11-30', 'id_category' => $this->almacen])->assertOk()->json();

        $this->assertSame([$this->yerba], array_column($json['products'], 'id_product'));
        $this->assertEquals(10.71, $json['totals']['margin_pct']);
        $this->assertEquals(['lines_without_cost' => 1, 'revenue' => 1200.0], $json['excluded']);
    }

    public function test_only_delivered_orders_count(): void
    {
        $this->line($this->order('2026-11-15', 'ready_to_ship'), $this->yerba, 3, 3600, 1000);
        $this->line($this->order('2026-11-15', 'failed'), $this->yerba, 3, 3600, 1000);

        $json = $this->report(['from' => '2026-11-01', 'to' => '2026-11-30'])->assertOk()->json();

        $this->assertSame([], $json['products']);
        $this->assertEquals(['lines' => 0, 'revenue' => 0.0, 'cost' => 0.0, 'margin' => 0.0, 'margin_pct' => null], $json['totals']);
    }

    public function test_negative_margin_and_line_without_category(): void
    {
        $sinCat = (int) DB::table('products')->insertGetId(['name' => 'Suelto', 'type_product' => 'u', 'id_category' => null]);
        $this->line($this->order('2026-11-15'), $sinCat, 2, 1000, 600);

        $row = $this->report(['from' => '2026-11-15', 'to' => '2026-11-15'])->assertOk()->json('products.0');

        $this->assertNull($row['id_category']);
        $this->assertNull($row['category']);
        $this->assertEquals(-200.0, $row['margin']);
        $this->assertEquals(-20.0, $row['margin_pct']);
    }

    public function test_administracion_can_see_the_report(): void
    {
        $this->report(['from' => '2026-11-01', 'to' => '2026-11-30'], 4)->assertOk();
    }

    public function test_other_roles_are_forbidden(): void
    {
        foreach ([2, 3, 5] as $roleId) {
            $this->report(['from' => '2026-11-01', 'to' => '2026-11-30'], $roleId)->assertStatus(403);
        }
    }

    public function test_guest_is_unauthorized(): void
    {
        $this->getJson('/api/v1/reports/profitability?from=2026-11-01&to=2026-11-30')->assertStatus(401);
    }

    public function test_validation_errors(): void
    {
        $this->report(['to' => '2026-11-30'])->assertStatus(422)->assertJsonValidationErrors('from');
        $this->report(['from' => '2026-11-01'])->assertStatus(422)->assertJsonValidationErrors('to');
        $this->report(['from' => '2026-11-30', 'to' => '2026-11-01'])->assertStatus(422)->assertJsonValidationErrors('to');
        $this->report(['from' => '01/11/2026', 'to' => '2026-11-30'])->assertStatus(422)->assertJsonValidationErrors('from');
        $this->report(['from' => '2026-11-01', 'to' => '2026-11-30', 'id_product' => 'x'])->assertStatus(422)->assertJsonValidationErrors('id_product');
        $this->report(['from' => '2025-01-01', 'to' => '2026-01-02'])->assertStatus(422)->assertJsonValidationErrors('to');
        $this->report(['from' => '2025-01-01', 'to' => '2026-01-01'])->assertOk();
    }
}
