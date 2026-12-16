<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Support\OrderDetailQuantityValidator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * Los productos de terceros (own_product = 0) ya no se distinguen: todos se
 * tratan como propios. Cubre: validación de stock al cargar líneas, el filtro
 * in_stock del listado y el comando de una sola vez que los desactiva.
 */
class ThirdPartyProductsRetiredTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $categoryA;

    /** @var int */
    private $categoryB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildOrderLinesSchema();
        $this->buildStockSchema();

        $this->categoryA = (int) DB::table('categories')->insertGetId(['name' => 'Almacén']);
        $this->categoryB = (int) DB::table('categories')->insertGetId(['name' => 'Fiambrería']);
    }

    private function makeProduct(array $overrides = []): int
    {
        return (int) DB::table('products')->insertGetId(array_merge([
            'name' => 'Producto',
            'id_category' => $this->categoryA,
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

    private function productStub(array $attributes): Product
    {
        return (new Product)->forceFill(array_merge([
            'interval_quantity' => 1,
            'type_product' => 'u',
        ], $attributes));
    }

    public function test_former_third_party_product_validates_stock(): void
    {
        $product = $this->productStub(['own_product' => 0, 'stock' => 10]);

        $this->assertSame(
            'Stock insuficiente. Disponible: 10 unidades',
            OrderDetailQuantityValidator::validateAmountAgainstProduct($product, 12)
        );
        $this->assertNull(OrderDetailQuantityValidator::validateAmountAgainstProduct($product, 10));
    }

    public function test_former_third_party_product_with_remainder_below_interval_is_restricted(): void
    {
        $product = $this->productStub(['own_product' => 0, 'stock' => 4, 'interval_quantity' => 6]);

        $this->assertNull(OrderDetailQuantityValidator::validateAmountAgainstProduct($product, 4));
        $this->assertStringContainsString(
            'Solo puede agregar el remanente disponible.',
            (string) OrderDetailQuantityValidator::validateAmountAgainstProduct($product, 2)
        );
    }

    public function test_weight_product_stock_message_uses_kg(): void
    {
        $product = $this->productStub(['own_product' => 0, 'stock' => 3, 'type_product' => 'w', 'interval_quantity' => 0.5]);

        $this->assertSame(
            'Stock insuficiente. Disponible: 3 kg',
            OrderDetailQuantityValidator::validateAmountAgainstProduct($product, 3.5)
        );
    }

    public function test_in_stock_filter_includes_former_third_party_products_and_respects_category(): void
    {
        $own = $this->makeProduct(['name' => 'Propio', 'stock' => 5, 'own_product' => 1]);
        $thirdPartyInStock = $this->makeProduct(['name' => 'Tercero con stock', 'stock' => 5, 'own_product' => 0]);
        $thirdPartyNoStock = $this->makeProduct(['name' => 'Tercero sin stock', 'stock' => 0, 'own_product' => 0]);
        $ownNoStock = $this->makeProduct(['name' => 'Propio sin stock', 'stock' => 0, 'own_product' => 1]);
        $otherCategory = $this->makeProduct([
            'name' => 'Otra categoría', 'stock' => 5, 'own_product' => 0, 'id_category' => $this->categoryB,
        ]);

        $actingAdmin = User::findOrFail($this->createUser(1));
        $this->actingAs($actingAdmin, 'api');

        $ids = collect($this->getJson('/api/v1/products?in_stock=1')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$own, $thirdPartyInStock, $otherCategory])->sort()->values()->all(), $ids);
        $this->assertNotContains($thirdPartyNoStock, $ids);
        $this->assertNotContains($ownNoStock, $ids);

        // Antes, el orWhere de in_stock se escapaba del filtro de categoría.
        $idsInCategory = collect($this->getJson('/api/v1/products?in_stock=1&id_category='.$this->categoryA)->assertOk()->json('data'))
            ->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$own, $thirdPartyInStock])->sort()->values()->all(), $idsInCategory);
    }

    public function test_deactivate_command_dry_run_does_not_touch_the_database(): void
    {
        $thirdA = $this->makeProduct(['name' => 'Tercero A', 'own_product' => 0]);
        $thirdB = $this->makeProduct(['name' => 'Tercero B', 'own_product' => 0]);
        $own = $this->makeProduct(['name' => 'Propio', 'own_product' => 1]);

        $this->assertSame(0, Artisan::call('products:deactivate-third-party', ['--dry-run' => true]));
        $this->assertStringContainsString(
            'Dry run: se desactivarían 2 productos de terceros (own_product = 0). No se modificó nada.',
            Artisan::output()
        );

        foreach ([$thirdA, $thirdB, $own] as $id) {
            $this->assertNull(DB::table('products')->where('id', $id)->value('deleted_at'));
        }
    }

    public function test_deactivate_command_soft_deletes_only_third_party_products_once(): void
    {
        $thirdA = $this->makeProduct(['name' => 'Tercero A', 'own_product' => 0]);
        $thirdB = $this->makeProduct(['name' => 'Tercero B', 'own_product' => 0]);
        $own = $this->makeProduct(['name' => 'Propio', 'own_product' => 1]);

        $this->assertSame(0, Artisan::call('products:deactivate-third-party'));
        $this->assertStringContainsString('Se desactivaron 2 productos de terceros (own_product = 0).', Artisan::output());

        // Soft delete: la fila sigue, con own_product intacto (historial y exportes).
        foreach ([$thirdA, $thirdB] as $id) {
            $row = DB::table('products')->where('id', $id)->first();
            $this->assertNotNull($row->deleted_at);
            $this->assertSame(0, (int) $row->own_product);
        }
        $this->assertNull(DB::table('products')->where('id', $own)->value('deleted_at'));

        // Segunda corrida: no hay nada pendiente.
        $this->assertSame(0, Artisan::call('products:deactivate-third-party', ['--dry-run' => true]));
        $this->assertStringContainsString('se desactivarían 0 productos', Artisan::output());
    }
}
