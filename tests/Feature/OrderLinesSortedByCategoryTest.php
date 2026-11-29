<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * Líneas de un pedido ordenadas por categoría (nombre) y luego por nombre de
 * producto, desempate por id de línea, sin categoría al final. Cada línea suma
 * `id_category` y `category` sin perder los campos que ya exponía.
 */
class OrderLinesSortedByCategoryTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $adminId;

    /** @var int */
    private $orderId;

    /** @var array<string,int> */
    private $categories = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildDeliverySchema();
        $this->buildOrderLinesSchema();

        $this->adminId = $this->createUser(1);
        $this->orderId = DB::table('orders')->insertGetId([
            'id_customer' => $this->createCustomer(),
            'id_user' => $this->adminId,
            'date' => '2026-11-20',
            'total' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['Lácteos', 'Bebidas', 'Almacén'] as $name) {
            $this->categories[$name] = (int) DB::table('categories')->insertGetId(['name' => $name]);
        }
    }

    private function product(string $name, ?string $category, string $type = 'unit'): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => $name,
            'id_category' => $category ? $this->categories[$category] : null,
            'type_product' => $type,
        ]);
    }

    private function line(int $productId, float $priceFinal = 100): int
    {
        return (int) DB::table('order_details')->insertGetId([
            'id_order' => $this->orderId,
            'id_product' => $productId,
            'quantity' => 1,
            'price_unit' => $priceFinal,
            'price_final' => $priceFinal,
            'discount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function showDetails(): array
    {
        $this->actingAs(User::findOrFail($this->adminId), 'api');

        return $this->getJson('/api/v1/orders/'.$this->orderId)->assertOk()->json('data.details');
    }

    /**
     * Carga mezclada (orden de carga ≠ orden esperado) y devuelve los ids de
     * línea en el orden esperado.
     */
    private function seedMixedLines(): array
    {
        $sinCat = $this->line($this->product('Aaa sin categoría', null));
        $yerba = $this->line($this->product('Yerba', 'Almacén'));
        $leche = $this->line($this->product('Leche', 'Lácteos'));
        $agua = $this->line($this->product('Agua', 'Bebidas'));
        $arroz = $this->line($this->product('Arroz', 'Almacén'));
        $coca = $this->line($this->product('Coca', 'Bebidas'));
        $manteca = $this->line($this->product('Manteca', 'Lácteos'));

        return [$arroz, $yerba, $agua, $coca, $leche, $manteca, $sinCat];
    }

    public function test_show_returns_lines_sorted_by_category_then_product_name(): void
    {
        $expected = $this->seedMixedLines();

        $details = $this->showDetails();

        $this->assertSame($expected, array_column($details, 'id'));
        $this->assertSame(
            ['Almacén', 'Almacén', 'Bebidas', 'Bebidas', 'Lácteos', 'Lácteos', null],
            array_column($details, 'category')
        );
        $this->assertSame(
            ['Arroz', 'Yerba', 'Agua', 'Coca', 'Leche', 'Manteca', 'Aaa sin categoría'],
            array_column($details, 'product_name')
        );
    }

    public function test_line_exposes_category_id_and_name(): void
    {
        $this->line($this->product('Leche', 'Lácteos'));

        $line = $this->showDetails()[0];

        $this->assertSame($this->categories['Lácteos'], $line['id_category']);
        $this->assertSame('Lácteos', $line['category']);
    }

    public function test_line_without_category_has_null_category_and_goes_last(): void
    {
        $sinCat = $this->line($this->product('Aceite', null));
        $leche = $this->line($this->product('Zapallo', 'Lácteos'));

        $details = $this->showDetails();

        $this->assertSame([$leche, $sinCat], array_column($details, 'id'));
        $this->assertNull($details[1]['id_category']);
        $this->assertNull($details[1]['category']);
    }

    public function test_soft_deleted_category_counts_as_no_category(): void
    {
        $borrada = $this->line($this->product('Aceite', 'Almacén'));
        $leche = $this->line($this->product('Leche', 'Lácteos'));
        DB::table('categories')->where('id', $this->categories['Almacén'])->update(['deleted_at' => now()]);

        $details = $this->showDetails();

        $this->assertSame([$leche, $borrada], array_column($details, 'id'));
        $this->assertNull($details[1]['category']);
        $this->assertNull($details[1]['id_category']);
    }

    public function test_same_category_and_name_is_tied_by_line_id(): void
    {
        $productId = $this->product('Leche', 'Lácteos');
        $first = $this->line($productId, 10);
        $otroLeche = $this->line($this->product('Leche', 'Lácteos'), 20);
        $second = $this->line($productId, 30);
        // Sin categoría con el mismo nombre: también por id.
        $sinA = $this->line($this->product('Pan', null));
        $sinB = $this->line($this->product('Pan', null));

        $this->assertSame([$first, $otroLeche, $second, $sinA, $sinB], array_column($this->showDetails(), 'id'));
    }

    public function test_existing_line_fields_are_kept(): void
    {
        $productId = $this->product('Queso', 'Lácteos', 'weight');
        $lineId = $this->line($productId, 250);

        $line = $this->showDetails()[0];

        foreach (['id', 'id_order', 'id_product', 'promotion_id', 'product_name', 'quantity', 'price_unit',
            'discount', 'price_final', 'weight', 'type_product', 'promotion', 'created_at', 'updated_at',
            'id_category', 'category'] as $key) {
            $this->assertArrayHasKey($key, $line);
        }
        $this->assertSame($lineId, $line['id']);
        // Sin cast en el modelo: el tipo de las FK depende del driver (SQLite = string).
        $this->assertEquals($this->orderId, $line['id_order']);
        $this->assertEquals($productId, $line['id_product']);
        $this->assertSame('Queso', $line['product_name']);
        $this->assertSame('weight', $line['type_product']);
        $this->assertNull($line['promotion']);
    }

    public function test_show_does_not_run_queries_per_line(): void
    {
        $this->line($this->product('Leche', 'Lácteos'));
        $this->line($this->product('Agua', 'Bebidas'));
        $few = $this->countShowQueries();

        foreach (['Arroz', 'Yerba', 'Fideos', 'Harina'] as $name) {
            $this->line($this->product($name, 'Almacén'));
        }
        $this->line($this->product('Sin', null));
        $many = $this->countShowQueries();

        $this->assertSame($few, $many);
    }

    private function countShowQueries(): int
    {
        $this->actingAs(User::findOrFail($this->adminId), 'api');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/orders/'.$this->orderId)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    public function test_details_index_by_order_uses_same_order_and_includes_category(): void
    {
        $expected = $this->seedMixedLines();
        $this->actingAs(User::findOrFail($this->adminId), 'api');

        $rows = $this->getJson('/api/v1/details?id_order='.$this->orderId)->assertOk()->json('data');

        $this->assertSame($expected, array_column($rows, 'id'));
        $this->assertSame('Almacén', $rows[0]['product']['category']['name']);
        $this->assertNull($rows[6]['product']['category']);
    }

    public function test_details_index_respects_explicit_sort(): void
    {
        $expected = $this->seedMixedLines();
        sort($expected);
        $this->actingAs(User::findOrFail($this->adminId), 'api');

        $rows = $this->getJson('/api/v1/details?id_order='.$this->orderId.'&sortBy=id&sortType=asc')
            ->assertOk()->json('data');

        $this->assertSame($expected, array_column($rows, 'id'));
    }

    public function test_detail_show_includes_category(): void
    {
        $lineId = $this->line($this->product('Agua', 'Bebidas'));
        $this->actingAs(User::findOrFail($this->adminId), 'api');

        $line = $this->getJson('/api/v1/details/'.$lineId)->assertOk()->json();

        $this->assertSame('Bebidas', $line['category']);
        $this->assertSame($this->categories['Bebidas'], $line['id_category']);
        $this->assertSame('Agua', $line['product_name']);
    }
    public function test_print_renders_with_sorted_lines(): void
    {
        $this->seedMixedLines();
        $this->actingAs(User::findOrFail($this->adminId), 'api');

        $printed = null;
        View::composer('templates.factura', function ($view) use (&$printed) {
            $printed = $view->getData()['details']->map(function ($d) {
                return $d->product->name;
            })->all();
        });

        $this->get('/api/v1/orders/'.$this->orderId.'/print')->assertOk();

        $this->assertSame(['Arroz', 'Yerba', 'Agua', 'Coca', 'Leche', 'Manteca', 'Aaa sin categoría'], $printed);
    }
}
