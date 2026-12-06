<?php

namespace Tests\Feature;

use App\Models\Enums\ProductPriceSource;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * order_details.cost_unit: snapshot de products.price_purchase al crear y
 * editar líneas, y backfill desde 2026-11-01 con product_prices.
 *
 * SQLite no prueba: tipos reales de MariaDB (price_final DOUBLE, weight
 * DECIMAL(4,2)), el ALTER TABLE en una tabla grande, ni tiempos del backfill
 * (medidos en una copia de la base, ver docs/module/orders/rentabilidad.md).
 */
class OrderLineCostTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $adminId;

    /** @var int */
    private $customerId;

    /** @var int */
    private $categoryId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildDeliverySchema();
        $this->buildOrderLinesSchema();
        $this->buildStockSchema();
        $this->buildOrderCostSchema();

        $this->adminId = $this->createUser(1);
        $this->customerId = $this->createCustomer();
        $this->categoryId = DB::table('categories')->insertGetId(['name' => 'Almacén']);
    }

    private function createProduct(array $overrides = []): int
    {
        return (int) DB::table('products')->insertGetId(array_merge([
            'name' => 'Yerba 1kg',
            'id_category' => $this->categoryId,
            'type_product' => 'u',
            'price_purchase' => 1000,
            'percentage_may' => 20,
            'percentage_min' => 45,
            'price_unit' => 1200,
            'price_min' => 1450,
            'stock' => 100,
            'interval_quantity' => 1,
            'own_product' => 1,
        ], $overrides));
    }

    private function createOrder(string $date, array $overrides = []): int
    {
        return (int) DB::table('orders')->insertGetId(array_merge([
            'id_customer' => $this->customerId,
            'id_user' => $this->adminId,
            'date' => $date,
            'status' => 'in_process',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function actingAsAdmin(): void
    {
        $this->actingAs(User::findOrFail($this->adminId), 'api');
    }

    private function costOf(int $lineId)
    {
        $cost = DB::table('order_details')->where('id', $lineId)->value('cost_unit');

        return $cost === null ? null : (float) $cost;
    }

    // ---- Snapshot al crear / editar ------------------------------------------

    public function test_creating_a_line_snapshots_the_current_purchase_price(): void
    {
        $productId = $this->createProduct(['price_purchase' => 1000]);
        $orderId = $this->createOrder('2026-12-06');
        $this->actingAsAdmin();

        $response = $this->postJson('/api/v1/details', [
            'id_order' => $orderId, 'id_product' => $productId, 'quantity' => 3, 'price_unit' => 1200,
            // El cliente no puede elegir el costo.
            'cost_unit' => 1,
        ])->assertStatus(201);

        $this->assertSame(1000.0, $this->costOf($response->json('id')));
        // No se expone en el resource.
        $this->assertArrayNotHasKey('cost_unit', $response->json());
    }

    public function test_editing_a_line_resnapshots_the_cost(): void
    {
        $productId = $this->createProduct(['price_purchase' => 1000]);
        $orderId = $this->createOrder('2026-12-06');
        $this->actingAsAdmin();
        $lineId = $this->postJson('/api/v1/details', [
            'id_order' => $orderId, 'id_product' => $productId, 'quantity' => 3, 'price_unit' => 1200,
        ])->assertStatus(201)->json('id');

        DB::table('products')->where('id', $productId)->update(['price_purchase' => 1100]);
        $this->putJson('/api/v1/details/'.$lineId, ['quantity' => 4])->assertOk();

        $this->assertSame(1100.0, $this->costOf($lineId));
    }

    public function test_changing_the_product_of_a_line_takes_the_new_product_cost(): void
    {
        $yerba = $this->createProduct(['price_purchase' => 1000]);
        $azucar = $this->createProduct(['name' => 'Azúcar', 'price_purchase' => 450]);
        $orderId = $this->createOrder('2026-12-06');
        $this->actingAsAdmin();
        $lineId = $this->postJson('/api/v1/details', [
            'id_order' => $orderId, 'id_product' => $yerba, 'quantity' => 3, 'price_unit' => 1200,
        ])->assertStatus(201)->json('id');

        $this->putJson('/api/v1/details/'.$lineId, ['id_product' => $azucar, 'price_unit' => 540])->assertOk();

        $this->assertSame(450.0, $this->costOf($lineId));
    }

    public function test_weight_product_stores_cost_per_kg(): void
    {
        $queso = $this->createProduct(['name' => 'Queso', 'type_product' => 'w', 'price_purchase' => 8000,
            'interval_quantity' => 0.01]);
        $orderId = $this->createOrder('2026-12-06');
        $this->actingAsAdmin();

        $lineId = $this->postJson('/api/v1/details', [
            'id_order' => $orderId, 'id_product' => $queso, 'quantity' => 1, 'weight' => 2.5, 'price_unit' => 10000,
        ])->assertStatus(201)->json('id');

        $line = DB::table('order_details')->where('id', $lineId)->first();
        // Costo por kg (como price_unit); el costo de la línea es cost_unit × weight.
        $this->assertSame(8000.0, (float) $line->cost_unit);
        $this->assertSame(25000.0, (float) $line->price_final);
    }

    public function test_product_without_cost_leaves_cost_unit_null(): void
    {
        $productId = $this->createProduct(['price_purchase' => 0]);
        $orderId = $this->createOrder('2026-12-06');
        $this->actingAsAdmin();

        $lineId = $this->postJson('/api/v1/details', [
            'id_order' => $orderId, 'id_product' => $productId, 'quantity' => 1, 'price_unit' => 100,
        ])->assertStatus(201)->json('id');

        $this->assertNull($this->costOf($lineId));
    }

    public function test_details_listing_does_not_expose_cost_unit(): void
    {
        $productId = $this->createProduct();
        $orderId = $this->createOrder('2026-12-06');
        $this->actingAsAdmin();
        $this->postJson('/api/v1/details', [
            'id_order' => $orderId, 'id_product' => $productId, 'quantity' => 1, 'price_unit' => 1200,
        ])->assertStatus(201);

        $row = $this->getJson('/api/v1/details?id_order='.$orderId)->assertOk()->json('data.0');

        $this->assertArrayNotHasKey('cost_unit', $row);
    }

    // ---- Backfill ------------------------------------------------------------

    private function price(int $productId, $cost, string $validFrom, string $source = ProductPriceSource::BACKFILL, ?int $stockDetail = 1, string $createdAt = '2026-12-04 13:56:41'): void
    {
        DB::table('product_prices')->insert([
            'id_product' => $productId,
            'price_purchase' => $cost,
            'valid_from' => $validFrom,
            'source' => $source,
            'is_approximate' => $source === ProductPriceSource::BACKFILL && $stockDetail !== null,
            'id_stock_detail' => $stockDetail,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    /** Línea insertada directo (sin snapshot), como las previas al deploy. */
    private function legacyLine(int $orderId, int $productId, array $overrides = []): int
    {
        return (int) DB::table('order_details')->insertGetId(array_merge([
            'id_order' => $orderId,
            'id_product' => $productId,
            'quantity' => 1,
            'price_unit' => 100,
            'price_final' => 100,
            'discount' => 0,
            'created_at' => '2026-11-01 10:00:00',
            'updated_at' => '2026-11-01 10:00:00',
        ], $overrides));
    }

    private function runBackfill(): void
    {
        $this->runMigration('2026_12_06_100001_backfill_order_details_cost_unit.php', 'BackfillOrderDetailsCostUnit');
    }

    public function test_backfill_only_touches_orders_from_the_cutoff(): void
    {
        $p = $this->createProduct();
        $this->price($p, 800, '2026-01-10 10:00:00');
        $before = $this->legacyLine($this->createOrder('2026-10-31'), $p);
        $onCutoff = $this->legacyLine($this->createOrder('2026-11-01'), $p);

        $this->runBackfill();

        $this->assertNull($this->costOf($before));
        $this->assertSame(800.0, $this->costOf($onCutoff));
    }

    public function test_backfill_picks_the_price_in_force_at_the_order_date(): void
    {
        $p = $this->createProduct(['price_purchase' => 950]);
        $this->price($p, 800, '2026-10-01 10:00:00');
        $this->price($p, 900, '2026-11-15 18:00:00');
        // Estado actual fechado el día en que corrió el backfill: se ignora.
        $this->price($p, 950, '2026-12-04 11:42:22', ProductPriceSource::BACKFILL, null, '2026-12-04 13:56:41');

        $nov10 = $this->legacyLine($this->createOrder('2026-11-10'), $p);
        $nov15 = $this->legacyLine($this->createOrder('2026-11-15'), $p);
        $dec05 = $this->legacyLine($this->createOrder('2026-12-05'), $p);

        $this->runBackfill();

        $this->assertSame(800.0, $this->costOf($nov10));
        // Cambio del mismo día: vigente (orders.date no tiene hora).
        $this->assertSame(900.0, $this->costOf($nov15));
        $this->assertSame(900.0, $this->costOf($dec05));
    }

    public function test_backfill_uses_current_state_row_when_its_date_is_real(): void
    {
        $p = $this->createProduct();
        $this->price($p, 800, '2026-10-01 10:00:00');
        // Estado actual con fecha real (última edición del producto), creada otro día.
        $this->price($p, 870, '2026-11-20 09:00:00', ProductPriceSource::BACKFILL, null, '2026-12-04 13:56:41');
        $this->price($p, 990, '2026-11-28 09:00:00', ProductPriceSource::MANUAL_EDIT, null, '2026-11-28 09:00:00');

        $nov25 = $this->legacyLine($this->createOrder('2026-11-25'), $p);
        $nov29 = $this->legacyLine($this->createOrder('2026-11-29'), $p);

        $this->runBackfill();

        $this->assertSame(870.0, $this->costOf($nov25));
        $this->assertSame(990.0, $this->costOf($nov29));
    }

    public function test_backfill_falls_back_to_the_oldest_row(): void
    {
        $p = $this->createProduct();
        $this->price($p, 700, '2026-11-20 10:00:00');
        $this->price($p, 750, '2026-11-25 10:00:00');
        $onlyIgnored = $this->createProduct(['name' => 'Solo estado actual']);
        $this->price($onlyIgnored, 640, '2026-12-04 11:00:00', ProductPriceSource::BACKFILL, null, '2026-12-04 13:56:41');

        $order = $this->createOrder('2026-11-05');
        $early = $this->legacyLine($order, $p);
        $ignoredOnly = $this->legacyLine($order, $onlyIgnored);

        $this->runBackfill();

        $this->assertSame(700.0, $this->costOf($early));
        $this->assertSame(640.0, $this->costOf($ignoredOnly));
    }

    public function test_backfill_leaves_null_without_usable_cost(): void
    {
        $zero = $this->createProduct(['name' => 'Sin costo', 'price_purchase' => 0]);
        $this->price($zero, 0, '2026-10-01 10:00:00');
        $noHistory = $this->createProduct(['name' => 'Sin historial']);
        $order = $this->createOrder('2026-11-10');
        $a = $this->legacyLine($order, $zero);
        $b = $this->legacyLine($order, $noHistory);

        $this->runBackfill();

        $this->assertNull($this->costOf($a));
        $this->assertNull($this->costOf($b));
    }

    public function test_backfill_is_idempotent_and_keeps_existing_snapshots(): void
    {
        $p = $this->createProduct();
        $this->price($p, 800, '2026-10-01 10:00:00');
        $order = $this->createOrder('2026-11-10');
        $legacy = $this->legacyLine($order, $p);
        $snapshotted = $this->legacyLine($order, $p, ['cost_unit' => 1234.5]);

        $this->runBackfill();
        $first = DB::table('order_details')->orderBy('id')->get()->toArray();
        $this->runBackfill();

        $this->assertEquals($first, DB::table('order_details')->orderBy('id')->get()->toArray());
        $this->assertSame(800.0, $this->costOf($legacy));
        $this->assertSame(1234.5, $this->costOf($snapshotted));
    }

    public function test_backfill_processes_more_than_one_batch(): void
    {
        $p = $this->createProduct();
        $this->price($p, 800, '2026-10-01 10:00:00');
        $order = $this->createOrder('2026-11-10');
        $rows = [];
        for ($i = 0; $i < 2105; $i++) {
            $rows[] = ['id_order' => $order, 'id_product' => $p, 'quantity' => 1, 'price_unit' => 1, 'price_final' => 1, 'discount' => 0];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('order_details')->insert($chunk);
        }

        $this->runBackfill();

        $this->assertSame(0, DB::table('order_details')->whereNull('cost_unit')->count());
        $this->assertSame(2105, DB::table('order_details')->where('cost_unit', 800)->count());
    }

    public function test_backfill_has_no_side_effects(): void
    {
        $p = $this->createProduct(['price_purchase' => 5000]);
        $this->price($p, 800, '2026-10-01 10:00:00');
        $order = $this->createOrder('2026-11-10', ['total' => 100, 'total_bruto' => 100]);
        // Varios lotes no hacen falta para probar la lógica; sí que no haya eventos.
        $line = $this->legacyLine($order, $p);
        $ordersBefore = DB::table('orders')->get()->toArray();
        $fired = [];
        Event::listen('eloquent.*', function ($event) use (&$fired) {
            if (preg_match('/^eloquent\.(saving|saved|creating|created|updating|updated)/', $event)) {
                $fired[] = $event;
            }
        });

        $this->runBackfill();

        $this->assertSame([], $fired);
        $row = DB::table('order_details')->where('id', $line)->first();
        // Costo histórico (800), no el actual del producto (5000).
        $this->assertSame(800.0, (float) $row->cost_unit);
        $this->assertSame('2026-11-01 10:00:00', $row->updated_at);
        $this->assertEquals($ordersBefore, DB::table('orders')->get()->toArray());
    }
}
