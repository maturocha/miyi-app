<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * Visibilidad del costo base (price_purchase) en ProductResource por rol:
 * admin lo ve en listado y detalle; administracion solo en el detalle
 * GET /products/{id} (carga de stock); el resto de los roles nunca.
 */
class ProductPurchasePriceVisibilityTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildOrderLinesSchema();
        $this->buildStockSchema();

        $categoryId = DB::table('categories')->insertGetId(['name' => 'Almacén']);
        $this->productId = (int) DB::table('products')->insertGetId([
            'name' => 'Yerba 1kg',
            'code_miyi' => 'Y1',
            'id_category' => $categoryId,
            'type_product' => 'u',
            'price_purchase' => 1000,
            'percentage_may' => 20,
            'percentage_min' => 45,
            'price_unit' => 1200,
            'price_min' => 1450,
            'stock' => 10,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    private function actingAsRole(int $roleId): void
    {
        $this->actingAs(User::findOrFail($this->createUser($roleId)), 'api');
    }

    private function showData(): array
    {
        return $this->getJson("/api/v1/products/{$this->productId}")->assertOk()->json('data');
    }

    private function indexItem(): array
    {
        $items = $this->getJson('/api/v1/products')->assertOk()->json('data');
        $this->assertCount(1, $items);

        return $items[0];
    }

    public function test_administracion_sees_purchase_price_on_show(): void
    {
        $this->actingAsRole(4);

        $data = $this->showData();

        $this->assertArrayHasKey('price_purchase', $data);
        $this->assertSame(1000.0, (float) $data['price_purchase']);
        // El resto de los campos solo-admin siguen cerrados.
        $this->assertArrayNotHasKey('percentage_may', $data);
        $this->assertArrayNotHasKey('percentage_min', $data);
        $this->assertArrayNotHasKey('show_store', $data);
    }

    public function test_administracion_does_not_see_purchase_price_on_index(): void
    {
        $this->actingAsRole(4);

        $this->assertArrayNotHasKey('price_purchase', $this->indexItem());
    }

    public function test_admin_still_sees_purchase_price_on_show_and_index(): void
    {
        $this->actingAsRole(1);

        $show = $this->showData();
        $this->assertSame(1000.0, (float) $show['price_purchase']);
        $this->assertArrayHasKey('percentage_may', $show);

        $item = $this->indexItem();
        $this->assertSame(1000.0, (float) $item['price_purchase']);
        $this->assertArrayHasKey('percentage_may', $item);
    }

    public function test_other_roles_do_not_see_purchase_price(): void
    {
        $this->actingAsRole(2);

        $this->assertArrayNotHasKey('price_purchase', $this->showData());
        $this->assertArrayNotHasKey('price_purchase', $this->indexItem());
    }
}
