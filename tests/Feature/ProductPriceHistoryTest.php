<?php

namespace Tests\Feature;

use App\Models\Enums\ProductPriceSource;
use App\Models\User;
use App\Services\ProductService;
use App\Services\StockEntryService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * Historial de precios (product_prices), check update_base_price en la carga de
 * stock y lógica del trigger tr_update_purchase_price_af_stock pasada a código.
 *
 * SQLite no tiene los triggers de MariaDB: tr_update_stock se simula en el test
 * de "el stock sube una sola vez".
 */
class ProductPriceHistoryTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $adminId;

    /** @var int */
    private $providerId;

    /** @var int */
    private $categoryId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildOrderLinesSchema();
        $this->buildStockSchema();

        $this->adminId = $this->createUser(1);
        $this->providerId = DB::table('providers')->insertGetId(['fullname' => 'Proveedor']);
        $this->categoryId = DB::table('categories')->insertGetId(['name' => 'Almacén']);
    }

    private function createProduct(array $overrides = []): int
    {
        return (int) DB::table('products')->insertGetId(array_merge([
            'name' => 'Yerba 1kg',
            'code_miyi' => 'Y1',
            'id_category' => $this->categoryId,
            'type_product' => 'u',
            'price_purchase' => 1000,
            'percentage_may' => 20,
            'percentage_min' => 45,
            'price_unit' => 1200,
            'price_min' => 1450,
            'stock' => 10,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ], $overrides));
    }

    private function product(int $id)
    {
        return DB::table('products')->where('id', $id)->first();
    }

    private function postStock(array $items, string $type = 'in')
    {
        $this->actingAs(User::findOrFail($this->adminId), 'api');

        return $this->postJson('/api/v1/stock', ['type' => $type, 'notes' => 'Remito', 'items' => $items]);
    }

    private function inLine(int $productId, $cost, array $extra = []): array
    {
        return array_merge([
            'id_product' => $productId,
            'quantity' => 5,
            'id_provider' => $this->providerId,
            'price_purchase' => $cost,
        ], $extra);
    }

    private function productPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Yerba 1kg',
            'code_miyi' => 'Y1',
            'id_category' => $this->categoryId,
            'interval_quantity' => 1,
            'own_product' => 1,
            'price_purchase' => '1000',
            'percentage_may' => '20',
            'percentage_min' => '45',
            'price_unit' => 1,
            'price_min' => 1,
            'bulto' => 1,
            'show_store' => 1,
            'min_stock' => 10,
            'type_product' => 'u',
        ], $overrides);
    }

    // ---- Fórmula -------------------------------------------------------------

    public function test_sale_prices_formula_rounds_to_two_decimals_and_allows_100_percent(): void
    {
        $this->assertSame(['price_unit' => '1200.00', 'price_min' => '1450.00'], ProductService::salePrices(1000, 20, 45));
        $this->assertSame(['price_unit' => '958.33', 'price_min' => '1083.33'], ProductService::salePrices('833.33', '15', '30'));
        // El trigger leía el % en FLOAT(4,2): 100 quedaba en 99.99 (999.90).
        $this->assertSame(['price_unit' => '500.00', 'price_min' => '1000.00'], ProductService::salePrices(500, 0, 100));
    }

    // ---- Carga de stock ------------------------------------------------------

    public function test_stock_in_with_check_updates_base_cost_and_prices_and_writes_history(): void
    {
        $withFlag = $this->createProduct();
        $withoutField = $this->createProduct(['name' => 'Azúcar', 'code_miyi' => 'A1']);

        $this->postStock([
            $this->inLine($withFlag, 1100, ['update_base_price' => true]),
            // Sin el campo: se comporta como antes (actualiza).
            $this->inLine($withoutField, 2000),
        ])->assertStatus(201);

        $p = $this->product($withFlag);
        $this->assertEquals(1100, $p->price_purchase);
        $this->assertEquals(1320, $p->price_unit);
        $this->assertEquals(1595, $p->price_min);
        $this->assertEquals(2400, $this->product($withoutField)->price_unit);

        $detail = DB::table('stock_details')->where('id_product', $withFlag)->first();
        $this->assertEquals(1, $detail->update_base_price);
        $this->assertNotNull($detail->created_at);

        $rows = DB::table('product_prices')->where('id_product', $withFlag)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(ProductPriceSource::STOCK_IN, $rows[0]->source);
        $this->assertEquals(1100, $rows[0]->price_purchase);
        $this->assertEquals(1320, $rows[0]->price_unit);
        $this->assertEquals(1595, $rows[0]->price_min);
        $this->assertEquals(20, $rows[0]->percentage_may);
        $this->assertEquals(45, $rows[0]->percentage_min);
        $this->assertEquals($this->adminId, $rows[0]->id_user);
        $this->assertEquals($detail->id, $rows[0]->id_stock_detail);
        $this->assertEquals(0, $rows[0]->is_approximate);
        $this->assertSame(1, DB::table('product_prices')->where('id_product', $withoutField)->count());
    }

    public function test_stock_in_without_check_keeps_prices_but_records_real_cost(): void
    {
        $id = $this->createProduct();

        $this->postStock([$this->inLine($id, 1300, ['update_base_price' => false])])->assertStatus(201);

        $p = $this->product($id);
        $this->assertEquals(1000, $p->price_purchase);
        $this->assertEquals(1200, $p->price_unit);
        $this->assertEquals(1450, $p->price_min);

        $detail = DB::table('stock_details')->where('id_product', $id)->first();
        $this->assertEquals(1300, $detail->price_purchase);
        $this->assertEquals(0, $detail->update_base_price);
        $this->assertSame(0, DB::table('product_prices')->count());
    }

    public function test_stock_in_with_zero_cost_does_not_move_prices(): void
    {
        $id = $this->createProduct();

        $this->postStock([$this->inLine($id, 0, ['update_base_price' => true])])->assertStatus(201);

        $this->assertEquals(1000, $this->product($id)->price_purchase);
        $this->assertEquals(0, DB::table('stock_details')->value('update_base_price'));
        $this->assertSame(0, DB::table('product_prices')->count());
    }

    public function test_stock_out_does_not_touch_prices(): void
    {
        $id = $this->createProduct();

        $this->postStock([['id_product' => $id, 'quantity' => 3]], 'out')->assertStatus(201);

        $detail = DB::table('stock_details')->first();
        $this->assertEquals(-3, $detail->quantity);
        $this->assertEquals(0, $detail->update_base_price);
        $this->assertEquals(1000, $this->product($id)->price_purchase);
        $this->assertSame(0, DB::table('product_prices')->count());
    }

    public function test_update_base_price_must_be_boolean(): void
    {
        $id = $this->createProduct();

        $this->postStock([$this->inLine($id, 1100, ['update_base_price' => 'quizás'])])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.update_base_price']);
    }

    public function test_service_does_not_add_stock_quantity(): void
    {
        $id = $this->createProduct();

        $this->postStock([$this->inLine($id, 1100)])->assertStatus(201);

        // Sin el trigger tr_update_stock (no existe en SQLite) nadie suma cantidad.
        $this->assertEquals(10, $this->product($id)->stock);
    }

    public function test_stock_rises_exactly_once_with_quantity_trigger_alive(): void
    {
        // Equivalente de tr_update_stock en el driver del test (suma la cantidad de la línea).
        $trigger = DB::getDriverName() === 'sqlite'
            ? 'CREATE TRIGGER tr_update_stock AFTER INSERT ON stock_details BEGIN
            UPDATE products SET stock = stock + NEW.quantity WHERE id = NEW.id_product; END'
            : 'CREATE TRIGGER tr_update_stock AFTER INSERT ON stock_details FOR EACH ROW
            UPDATE products SET stock = stock + NEW.quantity WHERE id = NEW.id_product';
        DB::unprepared($trigger);
        $id = $this->createProduct();

        $this->postStock([$this->inLine($id, 1100), $this->inLine($id, 1150, ['quantity' => 2])])->assertStatus(201);

        $p = $this->product($id);
        // 10 + 5 + 2: el save() del precio no pisa el stock que sumó el trigger.
        $this->assertEquals(17, $p->stock);
        $this->assertEquals(1150, $p->price_purchase);
        $this->assertSame(2, DB::table('product_prices')->where('source', ProductPriceSource::STOCK_IN)->count());
    }

    public function test_stock_entry_is_atomic(): void
    {
        $id = $this->createProduct();

        try {
            app(StockEntryService::class)->register([
                'type' => 'in',
                'items' => [
                    $this->inLine($id, 1100),
                    $this->inLine(9999, 1100), // producto inexistente: falla a mitad de la carga
                ],
            ], $this->adminId);
            $this->fail('Se esperaba una excepción');
        } catch (ModelNotFoundException $e) {
            // esperado
        }

        $this->assertSame(0, DB::table('stocks')->count());
        $this->assertSame(0, DB::table('stock_details')->count());
        $this->assertSame(0, DB::table('product_prices')->count());
        $this->assertEquals(1000, $this->product($id)->price_purchase);
    }

    // ---- Edición manual ------------------------------------------------------

    public function test_manual_edit_writes_history_and_recalculates_sale_prices(): void
    {
        $id = $this->createProduct();
        $this->actingAs(User::findOrFail($this->adminId), 'api');

        $this->putJson("/api/v1/products/$id", $this->productPayload([
            'price_purchase' => '1100',
            'percentage_may' => '30',
            // Lo que mande el front se ignora: se recalcula.
            'price_unit' => 99999,
        ]))->assertOk();

        $p = $this->product($id);
        $this->assertEquals(1430, $p->price_unit);
        $this->assertEquals(1595, $p->price_min);

        $row = DB::table('product_prices')->where('id_product', $id)->first();
        $this->assertSame(ProductPriceSource::MANUAL_EDIT, $row->source);
        $this->assertEquals(1100, $row->price_purchase);
        $this->assertEquals(30, $row->percentage_may);
        $this->assertEquals(1430, $row->price_unit);
        $this->assertEquals($this->adminId, $row->id_user);
        $this->assertNull($row->id_stock_detail);
    }

    public function test_edit_without_price_change_does_not_write_history(): void
    {
        $id = $this->createProduct();
        $this->actingAs(User::findOrFail($this->adminId), 'api');

        // Mismos valores ("1000" vs 1000.0 en la base) y otro nombre.
        $this->putJson("/api/v1/products/$id", $this->productPayload(['name' => 'Yerba 1 kg']))->assertOk();

        $this->assertSame('Yerba 1 kg', $this->product($id)->name);
        $this->assertSame(0, DB::table('product_prices')->count());
    }

    public function test_creating_a_product_writes_its_first_price(): void
    {
        $this->actingAs(User::findOrFail($this->adminId), 'api');

        $id = $this->postJson('/api/v1/products', $this->productPayload())->assertStatus(201)->json('data.id');

        $row = DB::table('product_prices')->where('id_product', $id)->first();
        $this->assertSame(ProductPriceSource::MANUAL_EDIT, $row->source);
        $this->assertEquals(1200, $row->price_unit);
        $this->assertEquals(1450, $row->price_min);
    }

    // ---- Backfill ------------------------------------------------------------

    private function seedHistory(): array
    {
        $a = $this->createProduct(['updated_at' => '2026-03-01 00:00:00']);
        $b = $this->createProduct(['name' => 'Azúcar', 'code_miyi' => 'A1', 'price_purchase' => 500,
            'percentage_may' => 10, 'percentage_min' => 20, 'price_unit' => 550, 'price_min' => 600]);

        $s1 = DB::table('stocks')->insertGetId(['date' => '2026-01-10', 'id_user' => $this->adminId, 'type' => 'in', 'created_at' => '2026-01-10 10:00:00']);
        $s2 = DB::table('stocks')->insertGetId(['date' => '2026-02-10', 'id_user' => $this->adminId, 'type' => 'in', 'created_at' => '2026-02-10 10:00:00']);
        $s3 = DB::table('stocks')->insertGetId(['date' => '2026-02-15', 'id_user' => $this->adminId, 'type' => 'out', 'created_at' => '2026-02-15 10:00:00']);
        // Insertadas fuera de orden de fecha a propósito.
        DB::table('stock_details')->insert([
            ['id_stock' => $s2, 'id_product' => $a, 'quantity' => 5, 'price_purchase' => 950, 'id_provider' => $this->providerId],
            ['id_stock' => $s1, 'id_product' => $a, 'quantity' => 5, 'price_purchase' => 900, 'id_provider' => $this->providerId],
            ['id_stock' => $s1, 'id_product' => $b, 'quantity' => 5, 'price_purchase' => 0, 'id_provider' => $this->providerId],
            ['id_stock' => $s3, 'id_product' => $a, 'quantity' => -2, 'price_purchase' => null, 'id_provider' => null],
        ]);

        return [$a, $b];
    }

    private function runBackfill(): void
    {
        $this->runMigration('2026_12_01_100003_backfill_product_prices.php', 'BackfillProductPrices');
    }

    public function test_backfill_builds_history_from_stock_entries_and_current_state(): void
    {
        [$a, $b] = $this->seedHistory();

        $this->runBackfill();

        $rowsA = DB::table('product_prices')->where('id_product', $a)->orderBy('id')->get();
        $this->assertCount(3, $rowsA);
        // Ingresos en orden de fecha, con los porcentajes actuales (20/45).
        $this->assertEquals([900, 950, 1000], $rowsA->pluck('price_purchase')->map(function ($v) { return (float) $v; })->all());
        $this->assertSame(['2026-01-10 10:00:00', '2026-02-10 10:00:00', '2026-03-01 00:00:00'], $rowsA->pluck('valid_from')->all());
        $this->assertEquals(1080, $rowsA[0]->price_unit);
        $this->assertEquals(1305, $rowsA[0]->price_min);
        $this->assertEquals([1, 1, 0], $rowsA->pluck('is_approximate')->map(function ($v) { return (int) $v; })->all());
        $this->assertEquals($this->adminId, $rowsA[0]->id_user);
        $this->assertNotNull($rowsA[0]->id_stock_detail);
        $this->assertNull($rowsA[2]->id_stock_detail);
        $this->assertSame([ProductPriceSource::BACKFILL], $rowsA->pluck('source')->unique()->values()->all());

        // B: el ingreso con costo 0 no cuenta; solo el estado actual.
        $rowsB = DB::table('product_prices')->where('id_product', $b)->get();
        $this->assertCount(1, $rowsB);
        $this->assertEquals(550, $rowsB[0]->price_unit);
        // Último ingreso de B no hay: la fecha más reciente es updated_at/created_at.
        $this->assertSame('2026-01-01 00:00:00', $rowsB[0]->valid_from);
    }

    public function test_backfill_current_state_is_newest_when_last_stock_is_after_last_edit(): void
    {
        [$a] = $this->seedHistory();
        DB::table('products')->where('id', $a)->update(['updated_at' => '2026-01-05 00:00:00']);

        $this->runBackfill();

        $current = DB::table('product_prices')->where('id_product', $a)->whereNull('id_stock_detail')->first();
        $this->assertSame('2026-02-10 10:00:00', $current->valid_from);
    }

    public function test_backfill_is_idempotent(): void
    {
        $this->seedHistory();

        $this->runBackfill();
        $first = DB::table('product_prices')->orderBy('id')->get()->toArray();
        $this->runBackfill();

        $this->assertEquals($first, DB::table('product_prices')->orderBy('id')->get()->toArray());
        $this->assertSame(4, count($first));
    }

    public function test_backfill_does_not_fire_observers_nor_touch_products(): void
    {
        $this->seedHistory();
        $productsBefore = DB::table('products')->orderBy('id')->get()->toArray();
        $fired = [];
        Event::listen('eloquent.*', function ($event) use (&$fired) {
            $fired[] = $event;
        });

        $this->runBackfill();

        $this->assertSame([], array_values(array_filter($fired, function ($e) {
            return strpos($e, 'eloquent.saved') === 0 || strpos($e, 'eloquent.created') === 0
                || strpos($e, 'eloquent.updated') === 0 || strpos($e, 'eloquent.creating') === 0
                || strpos($e, 'eloquent.updating') === 0 || strpos($e, 'eloquent.saving') === 0;
        })));
        $this->assertSame(0, DB::table('product_prices')->where('source', '<>', ProductPriceSource::BACKFILL)->count());
        $this->assertEquals($productsBefore, DB::table('products')->orderBy('id')->get()->toArray());
    }

    public function test_backfill_down_removes_only_backfill_rows(): void
    {
        $this->seedHistory();
        $this->runBackfill();
        $id = $this->createProduct(['name' => 'Nuevo', 'code_miyi' => 'N1']);
        $this->postStock([$this->inLine($id, 1100)])->assertStatus(201);

        (new \BackfillProductPrices())->down();

        $this->assertSame([ProductPriceSource::STOCK_IN], DB::table('product_prices')->pluck('source')->all());
    }

    // ---- Endpoints -----------------------------------------------------------

    public function test_product_show_embeds_last_price_changes_from_product_prices(): void
    {
        $id = $this->createProduct();
        $this->postStock([$this->inLine($id, 1100)])->assertStatus(201);
        $this->postStock([$this->inLine($id, 1200, ['update_base_price' => false])])->assertStatus(201);
        $this->postStock([$this->inLine($id, 1300)])->assertStatus(201);
        DB::table('product_prices')->where('price_purchase', 1100)->update(['valid_from' => '2026-05-01 10:00:00']);
        DB::table('product_prices')->where('price_purchase', 1300)->update(['valid_from' => '2026-06-01 10:00:00']);

        $data = $this->getJson("/api/v1/products/$id")->assertOk()->json('data');

        $this->assertSame(2, $data['history_prices_total']);
        $this->assertCount(2, $data['history_prices']);
        $first = $data['history_prices'][0];
        $this->assertSame([
            'id', 'price_purchase', 'percentage_min', 'percentage_may', 'price_min', 'price_unit', 'valid_from',
            'source', 'is_approximate', 'user', 'id_stock_detail', 'date', 'price',
        ], array_keys($first));
        $this->assertSame(1300.0, (float) $first['price_purchase']);
        $this->assertSame('2026-06-01 10:00:00', $first['valid_from']);
        $this->assertSame($first['valid_from'], $first['date']);
        $this->assertSame($first['price_purchase'], $first['price']);
        $this->assertSame('stock_in', $first['source']);
        $this->assertFalse($first['is_approximate']);
        $this->assertSame(['id' => $this->adminId, 'name' => 'Admin 1'], $first['user']);
        $this->assertIsInt($first['id_stock_detail']);
        $this->assertSame(1100.0, (float) $data['history_prices'][1]['price_purchase']);
    }

    public function test_product_show_limits_embedded_price_history(): void
    {
        $id = $this->createProduct();
        for ($i = 0; $i < 25; $i++) {
            DB::table('product_prices')->insert([
                'id_product' => $id, 'price_purchase' => 1000 + $i, 'valid_from' => '2026-01-01 00:00:00',
                'source' => 'backfill', 'is_approximate' => true,
            ]);
        }
        $this->actingAs(User::findOrFail($this->adminId), 'api');

        $data = $this->getJson("/api/v1/products/$id")->assertOk()->json('data');

        $this->assertCount(20, $data['history_prices']);
        $this->assertSame(25, $data['history_prices_total']);
        // Empate de fecha: id desc.
        $this->assertSame(1024.0, (float) $data['history_prices'][0]['price_purchase']);
    }

    public function test_price_history_endpoint_is_paginated(): void
    {
        $id = $this->createProduct();
        for ($i = 0; $i < 5; $i++) {
            DB::table('product_prices')->insert([
                'id_product' => $id, 'price_purchase' => 1000 + $i, 'valid_from' => '2026-01-0'.($i + 1).' 00:00:00',
                'source' => 'backfill', 'is_approximate' => true,
            ]);
        }
        $this->actingAs(User::findOrFail($this->adminId), 'api');

        $res = $this->getJson("/api/v1/products/$id/price-history?per_page=2&page=2")->assertOk();

        $this->assertSame(['current_page' => 2, 'last_page' => 3, 'per_page' => 2, 'total' => 5], $res->json('meta'));
        $this->assertSame([1002.0, 1001.0], array_map(function ($r) { return (float) $r['price_purchase']; }, $res->json('data')));
        $this->assertNull($res->json('data.0.user'));
    }

    public function test_price_history_endpoint_is_forbidden_for_other_roles(): void
    {
        $id = $this->createProduct();
        $this->actingAs(User::findOrFail($this->createUser(2)), 'api');

        $this->getJson("/api/v1/products/$id/price-history")->assertStatus(403);
    }
}
