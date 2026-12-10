<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * Ingresos de la tab Productos / Categorías de finanzas
 * (GET /api/v1/finance/dashboard/products, FinanceDashboardService::byProduct
 * y byCategory) frente a GET /api/v1/reports/profitability.
 *
 * Ambos usan la misma expresión de ingreso (ProfitabilityReportService::REVENUE_SQL)
 * y las mismas reglas de estado (solo delivered) y de fechas.
 *
 * SQLite no prueba: la aritmética DECIMAL/DOUBLE de MariaDB ni el ROUND() del
 * motor (acá se compara contra PHP round); el tipo real de orders.date en
 * producción (los inserts con hora en SQLite son texto, sin tipo, así que solo
 * prueban la comparación de cadenas del límite superior); ni el plan de
 * ejecución con los índices reales (orders_status_idx, orders_date_id_idx).
 */
class FinanceProductRevenueTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $zoneNorte;

    /** @var int */
    private $zoneSur;

    /** @var int */
    private $clienteNorte;

    /** @var int */
    private $clienteSur;

    /** @var int */
    private $clienteSinZona;

    /** @var int */
    private $almacen;

    /** @var int */
    private $fiambreria;

    /** @var int */
    private $yerba;

    /** @var int */
    private $queso;

    /** @var int */
    private $suelto;

    /** @var int */
    private $descontinuado;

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

        $this->clienteNorte = $this->createCustomerIn($nbNorte, 'Norte');
        $this->clienteSur = $this->createCustomerIn($nbSur, 'Sur');
        $this->clienteSinZona = $this->createCustomer('Sin zona');

        $this->almacen = (int) DB::table('categories')->insertGetId(['name' => 'Almacén']);
        $this->fiambreria = (int) DB::table('categories')->insertGetId(['name' => 'Fiambrería']);
        $viejas = (int) DB::table('categories')->insertGetId(['name' => 'Vieja', 'deleted_at' => now()]);

        $this->yerba = (int) DB::table('products')->insertGetId(['name' => 'Yerba', 'type_product' => 'u', 'id_category' => $this->almacen]);
        $this->queso = (int) DB::table('products')->insertGetId(['name' => 'Queso', 'type_product' => 'w', 'id_category' => $this->fiambreria]);
        $this->suelto = (int) DB::table('products')->insertGetId(['name' => 'Suelto', 'type_product' => 'u', 'id_category' => null]);
        $this->descontinuado = (int) DB::table('products')->insertGetId(['name' => 'Descontinuado', 'type_product' => 'u', 'id_category' => $viejas]);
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

    private function order(string $date, string $status = 'delivered', float $discount = 0, ?int $customerId = null): int
    {
        return (int) DB::table('orders')->insertGetId([
            'id_customer' => $customerId ?? $this->clienteNorte,
            'date' => $date,
            'status' => $status,
            'discount' => $discount,
            'delivery_cost' => 2000,
        ]);
    }

    /**
     * price_final es el importe de la línea ya con su descuento (calculateFinalPrice
     * o promoción); od.discount queda guardado solo como dato.
     */
    private function line(int $orderId, int $productId, float $quantity, float $priceFinal, float $lineDiscount = 0, ?float $costUnit = null, ?int $promotionId = null, ?float $weight = null): void
    {
        DB::table('order_details')->insert([
            'id_order' => $orderId,
            'id_product' => $productId,
            'quantity' => $quantity,
            'weight' => $weight,
            'price_unit' => $quantity > 0 ? $priceFinal / $quantity : 0,
            'price_final' => $priceFinal,
            'discount' => $lineDiscount,
            'promotion_id' => $promotionId,
            'cost_unit' => $costUnit,
        ]);
    }

    private function financeProducts(array $params, int $roleId = 1)
    {
        $this->actingAs(User::findOrFail($this->createUser($roleId)), 'api');

        return $this->getJson('/api/v1/finance/dashboard/products?'.http_build_query($params));
    }

    private function profitability(array $params)
    {
        $this->actingAs(User::findOrFail($this->createUser(1)), 'api');

        return $this->getJson('/api/v1/reports/profitability?'.http_build_query($params));
    }

    /** Parámetros del periodo de noviembre de 2026 para la tab de finanzas. */
    private function november(array $extra = []): array
    {
        return array_merge(['date_from' => '2026-11-01', 'date_to' => '2026-11-30'], $extra);
    }

    /** Revenue por producto de la tab, indexado por product_id. */
    private function revenueByProduct(array $json): array
    {
        $out = [];
        foreach ($json['by_product'] as $row) {
            $out[$row['product_id']] = $row['revenue_total'];
        }

        return $out;
    }

    public function test_line_discount_is_not_applied_a_second_time(): void
    {
        // 10 u × 1000 con 10 % de descuento de línea: price_final = 9000.
        $o = $this->order('2026-11-10');
        $this->line($o, $this->yerba, 10, 9000, 10);

        $json = $this->financeProducts($this->november())->assertOk()->json();

        $this->assertEquals(9000.0, $this->revenueByProduct($json)[$this->yerba]);
    }

    public function test_order_discount_is_applied_once_on_top_of_line_discount(): void
    {
        // price_final 9000 (línea con 10 %) y 10 % general del pedido: 9000 × 0.9 = 8100.
        $o = $this->order('2026-11-10', 'delivered', 10);
        $this->line($o, $this->yerba, 10, 9000, 10);

        $json = $this->financeProducts($this->november())->assertOk()->json();

        $this->assertEquals(8100.0, $this->revenueByProduct($json)[$this->yerba]);
    }

    public function test_promotion_price_is_used_as_is(): void
    {
        $promoId = (int) DB::table('promotions')->insertGetId(['name' => '2x1', 'type' => 'x_for_y']);
        // 2 u a 1000 con promoción 2x1: price_final 1000, sin descuento de línea.
        $o = $this->order('2026-11-10');
        $this->line($o, $this->yerba, 2, 1000, 0, null, $promoId);

        $json = $this->financeProducts($this->november())->assertOk()->json();

        $this->assertEquals(1000.0, $this->revenueByProduct($json)[$this->yerba]);
    }

    public function test_only_delivered_orders_count(): void
    {
        $this->line($this->order('2026-11-10'), $this->yerba, 1, 1000);
        foreach (['in_process', 'ready_to_ship', 'assigned_to_delivery', 'in_preparation', 'out_for_delivery', 'failed', 'cancelled'] as $status) {
            $this->line($this->order('2026-11-10', $status), $this->yerba, 1, 5000);
        }

        $json = $this->financeProducts($this->november())->assertOk()->json();

        $this->assertEquals(1000.0, $this->revenueByProduct($json)[$this->yerba]);
        $this->assertEquals(1000.0, $json['by_category'][0]['revenue_total']);
    }

    public function test_date_range_includes_the_last_full_day(): void
    {
        $this->line($this->order('2026-10-31'), $this->yerba, 1, 100);
        $this->line($this->order('2026-11-01'), $this->yerba, 1, 1);
        $this->line($this->order('2026-11-30'), $this->yerba, 1, 10);
        $this->line($this->order('2026-12-01'), $this->yerba, 1, 100000);

        $json = $this->financeProducts($this->november())->assertOk()->json();

        $this->assertEquals(11.0, $this->revenueByProduct($json)[$this->yerba]);
    }

    public function test_last_day_with_time_component_is_included(): void
    {
        // Si orders.date guardara hora, el límite superior (date_to exacto) dejaría
        // afuera el último día. SQLite compara el texto: esto prueba la regla de
        // "< date_to + 1 día", no el tipo real de la columna en MariaDB.
        $this->line($this->order('2026-11-30 18:45:00'), $this->yerba, 1, 10);
        $this->line($this->order('2026-12-01 00:00:00'), $this->yerba, 1, 100000);

        $json = $this->financeProducts($this->november())->assertOk()->json();

        $this->assertEquals(10.0, $this->revenueByProduct($json)[$this->yerba]);
    }

    public function test_product_without_category_is_kept_as_sin_categoria(): void
    {
        $this->line($this->order('2026-11-10'), $this->suelto, 2, 1000);
        $this->line($this->order('2026-11-10'), $this->descontinuado, 1, 500);

        $json = $this->financeProducts($this->november())->assertOk()->json();

        $rows = [];
        foreach ($json['by_product'] as $row) {
            $rows[$row['product_id']] = $row;
        }
        $this->assertNull($rows[$this->suelto]['category_id']);
        $this->assertSame('Sin categoria', $rows[$this->suelto]['category_name']);
        // Categoría borrada: misma regla que rentabilidad (se trata como sin categoría).
        $this->assertNull($rows[$this->descontinuado]['category_id']);
        $this->assertSame('Sin categoria', $rows[$this->descontinuado]['category_name']);

        $sinCat = collect($json['by_category'])->firstWhere('category_id', null);
        $this->assertNotNull($sinCat);
        $this->assertSame('Sin categoria', $sinCat['category_name']);
        $this->assertEquals(1500.0, $sinCat['revenue_total']);
    }

    public function test_customer_without_zone_is_kept_without_zone_filter_and_excluded_by_zone_filter(): void
    {
        $this->line($this->order('2026-11-10', 'delivered', 0, $this->clienteSinZona), $this->yerba, 1, 700);
        $this->line($this->order('2026-11-10', 'delivered', 0, $this->clienteNorte), $this->yerba, 1, 300);

        $sinFiltro = $this->financeProducts($this->november())->assertOk()->json();
        $this->assertEquals(1000.0, $this->revenueByProduct($sinFiltro)[$this->yerba]);

        $conZona = $this->financeProducts($this->november(['zone_id' => $this->zoneNorte]))->assertOk()->json();
        $this->assertEquals(300.0, $this->revenueByProduct($conZona)[$this->yerba]);
    }

    public function test_zone_filter_only_returns_that_zone(): void
    {
        $this->line($this->order('2026-11-10', 'delivered', 0, $this->clienteNorte), $this->yerba, 1, 300);
        $this->line($this->order('2026-11-10', 'delivered', 0, $this->clienteSur), $this->yerba, 1, 400);

        $json = $this->financeProducts($this->november(['zone_id' => $this->zoneSur]))->assertOk()->json();

        $this->assertEquals(400.0, $this->revenueByProduct($json)[$this->yerba]);
    }

    public function test_category_filter_excludes_lines_without_category(): void
    {
        $this->line($this->order('2026-11-10'), $this->queso, 1, 2500);
        $this->line($this->order('2026-11-10'), $this->suelto, 1, 700);

        $json = $this->financeProducts($this->november(['category_id' => $this->fiambreria]))->assertOk()->json();

        $this->assertSame([$this->queso], array_column($json['by_product'], 'product_id'));
        $this->assertSame([$this->fiambreria], array_column($json['by_category'], 'category_id'));
        $this->assertEquals(2500.0, $json['by_category'][0]['revenue_total']);
    }

    /**
     * Mismo periodo y mismos productos: la tab y el reporte de rentabilidad dan
     * el mismo ingreso. Todas las líneas tienen costo para que el reporte las
     * incluya; el caso sin costo está en el test siguiente.
     */
    public function test_parity_with_profitability_per_product_and_total(): void
    {
        $o1 = $this->order('2026-11-10', 'delivered', 10, $this->clienteNorte);
        $this->line($o1, $this->yerba, 10, 9000, 10, 1000);
        // Queso por peso: 5 % de descuento de línea, price_final 4750; con 10 % general → 4275.
        $this->line($o1, $this->queso, 2.5, 4750, 5, 1200, null, 2.5);

        $o2 = $this->order('2026-11-30', 'delivered', 0, $this->clienteSinZona);
        $this->line($o2, $this->yerba, 5, 6000, 0, 1000);
        $promo = (int) DB::table('promotions')->insertGetId(['name' => '2x1', 'type' => 'x_for_y']);
        $this->line($o2, $this->suelto, 2, 1000, 0, 600, $promo);
        $this->line($o2, $this->descontinuado, 1, 800, 0, 300);

        // Fuera del reporte y de la tab: no entregado y fuera de rango.
        $this->line($this->order('2026-11-12', 'cancelled', 10), $this->yerba, 3, 3600, 0, 1000);
        $this->line($this->order('2026-12-01', 'delivered', 0), $this->yerba, 3, 3600, 0, 1000);

        $tab = $this->financeProducts($this->november())->assertOk()->json();
        $rent = $this->profitability(['from' => '2026-11-01', 'to' => '2026-11-30'])->assertOk()->json();

        $this->assertSame(0, $rent['excluded']['lines_without_cost']);

        $tabRevenue = $this->revenueByProduct($tab);
        $rentRevenue = [];
        foreach ($rent['products'] as $p) {
            $rentRevenue[$p['id_product']] = $p['revenue'];
        }
        ksort($tabRevenue);
        ksort($rentRevenue);
        $this->assertEquals($rentRevenue, $tabRevenue);

        $tabTotal = round(array_sum(array_column($tab['by_product'], 'revenue_total')), 2);
        $this->assertEquals($rent['totals']['revenue'], $tabTotal);

        // Yerba: 9000 × 0.9 + 6000 = 14100; Queso 4750 × 0.9 = 4275; Suelto: promo 2x1 con price_final 1000 (sin descuento
        // adicional); Descontinuado 800.
        $this->assertEquals(14100.0, $tabRevenue[$this->yerba]);
        $this->assertEquals(4275.0, $tabRevenue[$this->queso]);
        $this->assertEquals(1000.0, $tabRevenue[$this->suelto]);
        $this->assertEquals(800.0, $tabRevenue[$this->descontinuado]);
        $this->assertEquals(20175.0, $tabTotal);
    }

    public function test_parity_with_profitability_filtered_by_product(): void
    {
        $o1 = $this->order('2026-11-10', 'delivered', 10);
        $this->line($o1, $this->queso, 1, 5000, 0, 1200, null, 2.5);
        $this->line($o1, $this->yerba, 10, 9000, 0, 1000);

        $tab = $this->financeProducts($this->november(['product_id' => $this->queso]))->assertOk()->json();
        $rent = $this->profitability(['from' => '2026-11-01', 'to' => '2026-11-30', 'id_product' => $this->queso])->assertOk()->json();

        $this->assertEquals($rent['totals']['revenue'], $tab['by_product'][0]['revenue_total']);
        $this->assertEquals(4500.0, $tab['by_product'][0]['revenue_total']);
    }

    /**
     * Lo que el reporte excluye por no tener costo sigue en la tab: el total de la
     * tab = ingreso del reporte + ingreso excluido.
     */
    public function test_tab_total_equals_profitability_total_plus_lines_without_cost(): void
    {
        $o1 = $this->order('2026-11-10', 'delivered', 10);
        $this->line($o1, $this->yerba, 10, 9000, 0, 1000);            // con costo: 8100
        $this->line($o1, $this->queso, 1, 5000, 0, null, null, 2.5);  // sin costo: 4500
        $this->line($this->order('2026-11-11'), $this->suelto, 1, 1200); // sin costo: 1200

        $tab = $this->financeProducts($this->november())->assertOk()->json();
        $rent = $this->profitability(['from' => '2026-11-01', 'to' => '2026-11-30'])->assertOk()->json();

        $this->assertEquals(8100.0, $rent['totals']['revenue']);
        $this->assertEquals(2, $rent['excluded']['lines_without_cost']);
        $this->assertEquals(5700.0, $rent['excluded']['revenue']);

        $tabTotal = round(array_sum(array_column($tab['by_product'], 'revenue_total')), 2);
        $this->assertEquals(13800.0, $tabTotal);
        $this->assertEquals(round($rent['totals']['revenue'] + $rent['excluded']['revenue'], 2), $tabTotal);
    }
}
