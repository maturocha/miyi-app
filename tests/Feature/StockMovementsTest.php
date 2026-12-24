<?php

namespace Tests\Feature;

use App\Models\Order_details;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * products.stock en código (sin triggers), por los caminos reales de la API:
 * líneas de pedido (alta, edición, borrado), borrado de pedido, carga de stock,
 * ABM de productos y productos de terceros (stock infinito, -1 fijo).
 *
 * Corre en SQLite y en MariaDB. La caracterización contra los triggers de
 * producción, con los tipos reales (stock INT, cantidades DECIMAL), está en
 * StockTriggerCharacterizationTest (solo MariaDB).
 */
class StockMovementsTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $adminId;

    /** @var int */
    private $customerId;

    /** @var int */
    private $categoryId;

    /** @var int */
    private $providerId;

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
        $this->providerId = DB::table('providers')->insertGetId(['fullname' => 'Proveedor']);
        $this->actingAs(User::findOrFail($this->adminId), 'api');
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
            'interval_quantity' => 1,
            'own_product' => 1,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ], $overrides));
    }

    private function createThirdPartyProduct(): int
    {
        return $this->createProduct(['name' => 'Gaseosa', 'own_product' => 0, 'stock' => Product::UNLIMITED_STOCK]);
    }

    private function createOrder(): int
    {
        return (int) DB::table('orders')->insertGetId([
            'id_customer' => $this->customerId,
            'id_user' => $this->adminId,
            'date' => '2026-12-24',
            'status' => 'in_process',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function addLine(int $orderId, int $productId, $quantity): int
    {
        return (int) $this->postJson('/api/v1/details', [
            'id_order' => $orderId, 'id_product' => $productId, 'quantity' => $quantity, 'price_unit' => 1200,
        ])->assertStatus(201)->json('id');
    }

    private function stock(int $productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('stock');
    }

    // ---- Líneas de pedido ----------------------------------------------------

    public function test_adding_a_line_takes_its_quantity(): void
    {
        $id = $this->createProduct();

        $this->addLine($this->createOrder(), $id, 3);

        $this->assertSame(7, $this->stock($id));
    }

    public function test_editing_the_quantity_moves_only_the_difference(): void
    {
        // Antes no había trigger de UPDATE: el stock quedaba en 7.
        $id = $this->createProduct();
        $lineId = $this->addLine($this->createOrder(), $id, 3);

        $this->putJson("/api/v1/details/$lineId", ['quantity' => 5])->assertOk();
        $this->assertSame(5, $this->stock($id));

        $this->putJson("/api/v1/details/$lineId", ['quantity' => 1])->assertOk();
        $this->assertSame(9, $this->stock($id));
    }

    public function test_editing_validates_against_stock_plus_what_the_line_already_has(): void
    {
        $id = $this->createProduct();
        $lineId = $this->addLine($this->createOrder(), $id, 8); // quedan 2

        // 8 -> 10 con 2 disponibles: alcanzan (faltan 2). Antes se rechazaba.
        $this->putJson("/api/v1/details/$lineId", ['quantity' => 10])->assertOk();
        $this->assertSame(0, $this->stock($id));

        // 10 -> 11 sin stock: se rechaza y no se mueve nada.
        $this->putJson("/api/v1/details/$lineId", ['quantity' => 11])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['quantity']);
        $this->assertSame(0, $this->stock($id));
        $this->assertEquals(10, DB::table('order_details')->where('id', $lineId)->value('quantity'));
    }

    public function test_editing_only_the_discount_with_zero_stock_is_allowed_and_does_not_move_stock(): void
    {
        $id = $this->createProduct();
        $lineId = $this->addLine($this->createOrder(), $id, 10);

        $this->putJson("/api/v1/details/$lineId", ['discount' => 10])->assertOk();

        $this->assertSame(0, $this->stock($id));
    }

    public function test_changing_the_product_of_a_line_returns_to_the_old_and_takes_from_the_new(): void
    {
        $a = $this->createProduct();
        $b = $this->createProduct(['name' => 'Azúcar', 'code_miyi' => 'A1', 'stock' => 20]);
        $lineId = $this->addLine($this->createOrder(), $a, 3);

        $this->putJson("/api/v1/details/$lineId", ['id_product' => $b, 'quantity' => 4])->assertOk();

        $this->assertSame(10, $this->stock($a));
        $this->assertSame(16, $this->stock($b));
    }

    public function test_deleting_a_line_returns_its_quantity(): void
    {
        $id = $this->createProduct();
        $lineId = $this->addLine($this->createOrder(), $id, 3);
        $this->putJson("/api/v1/details/$lineId", ['quantity' => 4])->assertOk();

        $this->deleteJson("/api/v1/details/$lineId")->assertOk();

        // Devuelve lo que la línea tenía guardado (4), no lo del alta (3).
        $this->assertSame(10, $this->stock($id));
    }

    public function test_deleting_a_line_uses_the_stored_quantity_even_if_the_model_is_stale(): void
    {
        $id = $this->createProduct();
        $lineId = $this->addLine($this->createOrder(), $id, 3);
        $stale = Order_details::findOrFail($lineId);
        $this->putJson("/api/v1/details/$lineId", ['quantity' => 6])->assertOk();

        DB::transaction(function () use ($stale) {
            $stale->delete();
        });

        $this->assertSame(10, $this->stock($id));
    }

    public function test_deleting_a_whole_order_returns_every_line(): void
    {
        $a = $this->createProduct();
        $b = $this->createProduct(['name' => 'Azúcar', 'code_miyi' => 'A1', 'stock' => 20]);
        $orderId = $this->createOrder();
        $this->addLine($orderId, $a, 3);
        $this->addLine($orderId, $b, 5);
        $this->addLine($orderId, $a, 2);
        $this->assertSame(5, $this->stock($a));
        $this->assertSame(15, $this->stock($b));

        $this->deleteJson("/api/v1/orders/$orderId")->assertOk();

        $this->assertSame(0, DB::table('orders')->where('id', $orderId)->count());
        $this->assertSame(10, $this->stock($a));
        $this->assertSame(20, $this->stock($b));
    }

    public function test_a_failed_line_write_does_not_move_stock(): void
    {
        $id = $this->createProduct();
        $orderId = $this->createOrder();

        try {
            DB::transaction(function () use ($orderId, $id) {
                Order_details::create([
                    'id_order' => $orderId, 'id_product' => $id, 'quantity' => 3, 'price_unit' => 1, 'price_final' => 3,
                ]);
                throw new \RuntimeException('falla después de la línea');
            });
        } catch (\RuntimeException $e) {
            // esperado
        }

        $this->assertSame(10, $this->stock($id));
    }

    public function test_stock_moves_with_an_atomic_update_and_without_touching_updated_at(): void
    {
        $id = $this->createProduct();
        DB::enableQueryLog();

        Product::moveStock($id, -3);

        $sql = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        $grammar = DB::getQueryGrammar();
        $this->assertStringContainsString($grammar->wrap('stock').' = '.$grammar->wrap('stock').' - 3', $sql);
        $this->assertStringNotContainsString('select', strtolower($sql));
        $this->assertSame(7, $this->stock($id));
        $this->assertSame('2026-01-01 00:00:00', (string) DB::table('products')->where('id', $id)->value('updated_at'));
    }

    // ---- Carga de stock ------------------------------------------------------

    public function test_stock_in_and_out_move_stock(): void
    {
        $id = $this->createProduct();

        $this->postJson('/api/v1/stock', ['type' => 'in', 'items' => [
            ['id_product' => $id, 'quantity' => 5, 'id_provider' => $this->providerId, 'price_purchase' => 0],
        ]])->assertStatus(201);
        $this->assertSame(15, $this->stock($id));

        $this->postJson('/api/v1/stock', ['type' => 'out', 'items' => [['id_product' => $id, 'quantity' => 4]]])
            ->assertStatus(201);
        $this->assertSame(11, $this->stock($id));
    }

    public function test_deleting_a_stock_movement_reverts_its_lines(): void
    {
        // La API no lo permite (405), pero el modelo revierte si algún camino lo hace.
        $id = $this->createProduct();
        $this->postJson('/api/v1/stock', ['type' => 'in', 'items' => [
            ['id_product' => $id, 'quantity' => 5, 'id_provider' => $this->providerId, 'price_purchase' => 0],
            ['id_product' => $id, 'quantity' => 2, 'id_provider' => $this->providerId, 'price_purchase' => 0],
        ]])->assertStatus(201);
        $this->assertSame(17, $this->stock($id));

        $this->deleteJson('/api/v1/stock/'.DB::table('stocks')->value('id'))->assertStatus(405);
        $this->assertSame(17, $this->stock($id));

        DB::transaction(function () {
            Stock::firstOrFail()->delete();
        });

        $this->assertSame(10, $this->stock($id));
        $this->assertSame(0, DB::table('stock_details')->count());
    }

    public function test_editing_a_stock_line_moves_the_difference(): void
    {
        $id = $this->createProduct();
        $this->postJson('/api/v1/stock', ['type' => 'in', 'items' => [
            ['id_product' => $id, 'quantity' => 5, 'id_provider' => $this->providerId, 'price_purchase' => 0],
        ]])->assertStatus(201);

        DB::transaction(function () {
            Stock::firstOrFail()->lines()->firstOrFail()->update(['quantity' => 3]);
        });

        $this->assertSame(13, $this->stock($id));
    }

    // ---- Terceros: stock infinito --------------------------------------------

    public function test_third_party_stock_stays_unlimited_through_orders_and_stock_movements(): void
    {
        $id = $this->createThirdPartyProduct();
        $orderId = $this->createOrder();

        // Sin stock que alcance: terceros no valida stock (igual que antes).
        $lineId = $this->addLine($orderId, $id, 30);
        $this->assertSame(-1, $this->stock($id));

        $this->putJson("/api/v1/details/$lineId", ['quantity' => 40])->assertOk();
        $this->assertSame(-1, $this->stock($id));

        $this->postJson('/api/v1/stock', ['type' => 'in', 'items' => [
            ['id_product' => $id, 'quantity' => 5, 'id_provider' => $this->providerId, 'price_purchase' => 0],
        ]])->assertStatus(201);
        $this->assertSame(-1, $this->stock($id));

        $this->deleteJson("/api/v1/details/$lineId")->assertOk();
        $this->assertSame(-1, $this->stock($id));

        // Sigue apareciendo como disponible en el filtro in_stock.
        $ids = collect($this->getJson('/api/v1/products?in_stock=1')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($id, $ids);
    }

    // ---- ABM de productos ----------------------------------------------------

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
            // No está en las reglas: se ignora. Y aunque llegara, el alta lo pisa.
            'stock' => 50,
        ], $overrides);
    }

    public function test_creating_a_product_starts_stock_at_zero_or_unlimited(): void
    {
        $own = $this->postJson('/api/v1/products', $this->productPayload(['own_product' => true]))->assertCreated()->json('data.id');
        $third = $this->postJson('/api/v1/products', $this->productPayload(['own_product' => false, 'code_miyi' => 'T1']))->assertCreated()->json('data.id');

        $this->assertSame(0, $this->stock($own));
        $this->assertSame(-1, $this->stock($third));

        // Fuera del ABM también (antes lo forzaba el trigger de INSERT).
        $direct = Product::create(['name' => 'X', 'id_category' => $this->categoryId, 'own_product' => 1, 'stock' => 50, 'price_unit' => 1, 'price_purchase' => 1, 'price_min' => 1]);
        $this->assertSame(0, $this->stock($direct->id));
    }

    public function test_changing_own_product_resets_stock_and_other_edits_keep_it(): void
    {
        $id = $this->createProduct(['stock' => 7]);

        // own_product llega como true/"1" y en la base está 1: no es un cambio.
        $this->putJson("/api/v1/products/$id", $this->productPayload(['own_product' => true, 'name' => 'Yerba 500g']))->assertOk();
        $this->assertSame(7, $this->stock($id));
        $this->putJson("/api/v1/products/$id", $this->productPayload(['own_product' => '1']))->assertOk();
        $this->assertSame(7, $this->stock($id));

        $this->putJson("/api/v1/products/$id", $this->productPayload(['own_product' => false]))->assertOk();
        $this->assertSame(-1, $this->stock($id));

        $this->putJson("/api/v1/products/$id", $this->productPayload(['own_product' => '0', 'name' => 'Otro']))->assertOk();
        $this->assertSame(-1, $this->stock($id));

        $this->putJson("/api/v1/products/$id", $this->productPayload(['own_product' => 1]))->assertOk();
        $this->assertSame(0, $this->stock($id));
    }
}
