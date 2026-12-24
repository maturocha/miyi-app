<?php

namespace Tests\Feature;

use App\Models\Order_details;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Stock_details;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Caracterización de los 5 triggers de stock contra MariaDB: para cada uno, el
 * mismo movimiento con el trigger de producción (antes) y con el código nuevo
 * sin triggers (después) deja el mismo products.stock.
 *
 * Usa el DDL real de database/schema/mysql-schema.sql (stock INT, cantidades
 * de pedido DECIMAL(8,2), FKs reales), así se prueba también el redondeo de
 * cantidades fraccionarias y las FKs de stock_details.
 *
 * Única diferencia buscada: productos de terceros (own_product = 0). Los
 * triggers les sumaban y restaban igual y el -1 se corría; ahora quedan en -1.
 *
 * Solo MariaDB: SQLite no tiene estos triggers ni estos tipos.
 */
class StockTriggerCharacterizationTest extends TestCase
{
    const TABLES = [
        'roles', 'users', 'categories', 'customers', 'orders', 'promotions', 'products',
        'order_details', 'providers', 'stocks', 'stock_details', 'product_prices',
    ];

    /** @var int */
    private $userId;

    /** @var int */
    private $categoryId;

    /** @var int */
    private $providerId;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Caracterización de triggers: solo MariaDB (phpunit.mariadb.xml).');
        }

        $this->createProductionTables();
        require_once database_path('migrations/2026_12_24_100000_drop_stock_triggers.php');
        require_once database_path('migrations/2026_12_24_100001_restrict_stock_details_foreign_keys.php');

        DB::table('roles')->insert(['id' => 1, 'name' => 'Admin', 'key' => 'admin']);
        $this->userId = DB::table('users')->insertGetId([
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'x', 'role_id' => 1,
        ]);
        $this->categoryId = DB::table('categories')->insertGetId(['name' => 'Almacén']);
        $this->providerId = DB::table('providers')->insertGetId(['fullname' => 'Proveedor']);
    }

    private function createProductionTables(): void
    {
        $dump = file_get_contents(database_path('schema/mysql-schema.sql'));
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (self::TABLES as $table) {
            $this->assertSame(1, preg_match('/CREATE TABLE `'.$table.'` \(.*?\) ENGINE=[^;]*;/s', $dump, $m), "Falta $table en el esquema base");
            DB::unprepared($m[0]);
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    private function createTriggers(): void
    {
        (new \DropStockTriggers())->down();
    }

    private function dropTriggers(): void
    {
        (new \DropStockTriggers())->up();
    }

    /**
     * @return string[]
     */
    private function stockTriggers(): array
    {
        return collect(DB::select('SHOW TRIGGERS'))->pluck('Trigger')->intersect(\DropStockTriggers::TRIGGERS)->values()->all();
    }

    private function insertProduct(int $stock, int $own = 1, array $extra = []): int
    {
        // Con el trigger de INSERT vivo el stock se pisa; se fija después con un
        // UPDATE que no cambia own_product (el trigger de UPDATE no actúa).
        $id = (int) DB::table('products')->insertGetId(array_merge([
            'name' => 'Producto', 'id_category' => $this->categoryId, 'own_product' => $own,
            'price_unit' => 1200, 'price_purchase' => 1000, 'price_min' => 1450, 'stock' => $stock,
        ], $extra));
        DB::table('products')->where('id', $id)->update(['stock' => $stock]);

        return $id;
    }

    private function insertOrder(): int
    {
        return (int) DB::table('orders')->insertGetId(['date' => '2026-12-24', 'id_user' => $this->userId]);
    }

    private function insertStock(string $type = 'in'): int
    {
        return (int) DB::table('stocks')->insertGetId(['date' => '2026-12-24', 'id_user' => $this->userId, 'type' => $type]);
    }

    private function stock(int $productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('stock');
    }

    /**
     * Corre $operation con los triggers de producción (sobre $before, con SQL
     * directo, como lo veía la base) y sin triggers con el código nuevo (sobre
     * $after). Devuelve [stock antes, stock después].
     *
     * @param callable $withTriggers fn(int $productId)
     * @param callable $withCode fn(int $productId)
     * @return int[]
     */
    private function both(int $initialStock, int $own, callable $withTriggers, callable $withCode, array $extra = []): array
    {
        $before = $this->insertProduct($initialStock, $own, $extra);
        $after = $this->insertProduct($initialStock, $own, $extra);

        $this->createTriggers();
        $withTriggers($before);
        $this->dropTriggers();

        $this->assertSame([], $this->stockTriggers());
        DB::transaction(function () use ($withCode, $after) {
            $withCode($after);
        });

        return [$this->stock($before), $this->stock($after)];
    }

    // ---- 1. tr_update_stock: AFTER INSERT stock_details -----------------------

    public function test_tr_update_stock_stock_in_and_out(): void
    {
        foreach ([5, -3, 1] as $quantity) {
            [$triggers, $code] = $this->both(10, 1, function ($id) use ($quantity) {
                DB::table('stock_details')->insert(['id_stock' => $this->insertStock(), 'id_product' => $id, 'quantity' => $quantity]);
            }, function ($id) use ($quantity) {
                Stock_details::create(['id_stock' => $this->insertStock(), 'id_product' => $id, 'quantity' => $quantity]);
            });

            $this->assertSame(10 + $quantity, $triggers);
            $this->assertSame($triggers, $code, "stock_details quantity=$quantity");
        }
    }

    // ---- 2. tr_update_stock_af_order: AFTER INSERT order_details -------------

    public function test_tr_update_stock_af_order_including_fractional_quantities(): void
    {
        // stock es INT y quantity DECIMAL(8,2): la base redondea cada movimiento
        // (10 - 1.5 = 8.5 -> 9). El código tiene que dar lo mismo.
        foreach (['3', '1.5', '0.25', '2.5', '0.5', '0.75', '1.6', '12'] as $quantity) {
            [$triggers, $code] = $this->both(10, 1, function ($id) use ($quantity) {
                DB::table('order_details')->insert(['id_order' => $this->insertOrder(), 'id_product' => $id, 'quantity' => $quantity, 'price_unit' => 1, 'price_final' => 1]);
            }, function ($id) use ($quantity) {
                Order_details::create(['id_order' => $this->insertOrder(), 'id_product' => $id, 'quantity' => $quantity, 'price_unit' => 1, 'price_final' => 1]);
            });

            $this->assertSame($triggers, $code, "order_details quantity=$quantity");
        }
    }

    public function test_tr_update_stock_af_order_moves_soft_deleted_products_too(): void
    {
        [$triggers, $code] = $this->both(10, 1, function ($id) {
            DB::table('order_details')->insert(['id_order' => $this->insertOrder(), 'id_product' => $id, 'quantity' => 4, 'price_unit' => 1, 'price_final' => 1]);
        }, function ($id) {
            Order_details::create(['id_order' => $this->insertOrder(), 'id_product' => $id, 'quantity' => 4, 'price_unit' => 1, 'price_final' => 1]);
        }, ['deleted_at' => '2026-12-01 00:00:00']);

        $this->assertSame(6, $triggers);
        $this->assertSame($triggers, $code);
    }

    // ---- 3. tr_update_stock_af_delete_order: BEFORE DELETE order_details -----

    public function test_tr_update_stock_af_delete_order(): void
    {
        foreach (['3', '1.5', '0.25'] as $quantity) {
            [$triggers, $code] = $this->both(10, 1, function ($id) use ($quantity) {
                $line = DB::table('order_details')->insertGetId(['id_order' => $this->insertOrder(), 'id_product' => $id, 'quantity' => $quantity, 'price_unit' => 1, 'price_final' => 1]);
                DB::table('order_details')->where('id', $line)->delete();
            }, function ($id) use ($quantity) {
                $line = Order_details::create(['id_order' => $this->insertOrder(), 'id_product' => $id, 'quantity' => $quantity, 'price_unit' => 1, 'price_final' => 1]);
                Order_details::findOrFail($line->id)->delete();
            });

            $this->assertSame($triggers, $code, "alta y baja quantity=$quantity");
        }
    }

    public function test_deleting_an_order_is_restricted_by_its_lines(): void
    {
        // order_details.id_order no tiene ON DELETE CASCADE: no hay borrado en
        // cascada que saltee el stock. OrdersController borra las líneas antes.
        $id = $this->insertProduct(10);
        $orderId = $this->insertOrder();
        Order_details::create(['id_order' => $orderId, 'id_product' => $id, 'quantity' => 2, 'price_unit' => 1, 'price_final' => 1]);

        $this->expectException(QueryException::class);
        DB::table('orders')->where('id', $orderId)->delete();
    }

    // ---- 4. tr_set_own_product_af_create_product: BEFORE INSERT products -----

    public function test_tr_set_own_product_af_create_product(): void
    {
        foreach ([1 => 0, 0 => -1] as $own => $expected) {
            $this->createTriggers();
            $withTrigger = (int) DB::table('products')->insertGetId([
                'name' => 'T', 'id_category' => $this->categoryId, 'own_product' => $own,
                'price_unit' => 1, 'price_purchase' => 1, 'price_min' => 1, 'stock' => 50,
            ]);
            $this->dropTriggers();

            $withCode = Product::create([
                'name' => 'C', 'id_category' => $this->categoryId, 'own_product' => $own,
                'price_unit' => 1, 'price_purchase' => 1, 'price_min' => 1, 'stock' => 50,
            ]);

            $this->assertSame($expected, $this->stock($withTrigger));
            $this->assertSame($this->stock($withTrigger), $this->stock($withCode->id), "own_product=$own");
        }
        // Sin own_product: default de la columna (1, propio) -> 0.
        $this->createTriggers();
        $withTrigger = (int) DB::table('products')->insertGetId([
            'name' => 'T', 'id_category' => $this->categoryId, 'price_unit' => 1, 'price_purchase' => 1, 'price_min' => 1, 'stock' => 50,
        ]);
        $this->dropTriggers();
        $withCode = Product::create(['name' => 'C', 'id_category' => $this->categoryId, 'price_unit' => 1, 'price_purchase' => 1, 'price_min' => 1, 'stock' => 50]);
        $this->assertSame(0, $this->stock($withTrigger));
        $this->assertSame(0, $this->stock($withCode->id));
    }

    // ---- 5. tr_set_own_product_af_update_product: BEFORE UPDATE products -----

    public function test_tr_set_own_product_af_update_product(): void
    {
        $cases = [
            // [own inicial, own nuevo (como lo manda el ABM), otros cambios]
            [1, 0, []],
            [0, 1, []],
            [1, 1, ['name' => 'Renombrado']],
            [0, 0, ['name' => 'Renombrado']],
            [1, true, ['name' => 'Renombrado']],
            [1, '1', ['min_stock' => 3]],
            [0, false, ['name' => 'Renombrado']],
            [1, false, []],
        ];

        foreach ($cases as [$from, $to, $changes]) {
            $data = array_merge(['own_product' => (int) (bool) $to], $changes);
            [$triggers, $code] = $this->both(7, $from, function ($id) use ($data) {
                DB::table('products')->where('id', $id)->update($data);
            }, function ($id) use ($to, $changes) {
                Product::findOrFail($id)->fill(array_merge(['own_product' => $to], $changes))->save();
            });

            $this->assertSame($triggers, $code, 'own '.var_export($from, true).' -> '.var_export($to, true));
        }
    }

    // ---- Terceros: la diferencia buscada -------------------------------------

    public function test_third_party_stock_drifted_with_triggers_and_stays_unlimited_now(): void
    {
        [$triggers, $code] = $this->both(Product::UNLIMITED_STOCK, 0, function ($id) {
            DB::table('order_details')->insert(['id_order' => $this->insertOrder(), 'id_product' => $id, 'quantity' => 3, 'price_unit' => 1, 'price_final' => 1]);
            DB::table('stock_details')->insert(['id_stock' => $this->insertStock(), 'id_product' => $id, 'quantity' => 5]);
        }, function ($id) {
            Order_details::create(['id_order' => $this->insertOrder(), 'id_product' => $id, 'quantity' => 3, 'price_unit' => 1, 'price_final' => 1]);
            Stock_details::create(['id_stock' => $this->insertStock(), 'id_product' => $id, 'quantity' => 5]);
        });

        $this->assertSame(1, $triggers); // -1 - 3 + 5
        $this->assertSame(Product::UNLIMITED_STOCK, $code);
    }

    // ---- Migraciones ---------------------------------------------------------

    public function test_migration_drops_the_five_triggers_and_down_recreates_them(): void
    {
        $this->createTriggers();
        $this->assertEqualsCanonicalizing(\DropStockTriggers::TRIGGERS, $this->stockTriggers());

        $this->dropTriggers();
        $this->assertSame([], $this->stockTriggers());

        // up() es idempotente (DROP TRIGGER IF EXISTS).
        $this->dropTriggers();
        $this->assertSame([], $this->stockTriggers());
    }

    public function test_stock_details_foreign_keys_restrict_cascading_deletes(): void
    {
        $id = $this->insertProduct(10);

        // Hoy (CASCADE): borrar la cabecera borra las líneas sin tocar el stock.
        $stockId = $this->insertStock();
        Stock_details::create(['id_stock' => $stockId, 'id_product' => $id, 'quantity' => 5, 'id_provider' => $this->providerId]);
        DB::table('stocks')->where('id', $stockId)->delete();
        $this->assertSame(0, DB::table('stock_details')->count());
        $this->assertSame(15, $this->stock($id)); // corrido: la línea ya no existe

        (new \RestrictStockDetailsForeignKeys())->up();

        $stockId = $this->insertStock();
        Stock_details::create(['id_stock' => $stockId, 'id_product' => $id, 'quantity' => 5, 'id_provider' => $this->providerId]);
        $this->assertSame(20, $this->stock($id));

        try {
            DB::table('stocks')->where('id', $stockId)->delete();
            $this->fail('Se esperaba que la FK RESTRICT bloquee el borrado');
        } catch (QueryException $e) {
            // esperado
        }
        try {
            DB::table('providers')->where('id', $this->providerId)->delete();
            $this->fail('Se esperaba que la FK RESTRICT bloquee el borrado del proveedor');
        } catch (QueryException $e) {
            // esperado
        }

        // El camino válido: Stock::delete() borra las líneas y revierte su stock.
        DB::transaction(function () use ($stockId) {
            Stock::findOrFail($stockId)->delete();
        });
        $this->assertSame(15, $this->stock($id));
        $this->assertSame(0, DB::table('stocks')->where('id', $stockId)->count());

        (new \RestrictStockDetailsForeignKeys())->down();
        $rules = collect(DB::select(
            "SELECT CONSTRAINT_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_details'"
        ))->pluck('DELETE_RULE', 'CONSTRAINT_NAME')->all();
        $this->assertSame('CASCADE', $rules['stock_details_id_stock_foreign']);
        $this->assertSame('CASCADE', $rules['stock_details_id_provider_foreign']);
    }

    // ---- Comando de corrección de datos --------------------------------------

    public function test_reconcile_command_dry_run_writes_nothing_and_run_fixes_third_party_and_own(): void
    {
        $third = $this->insertProduct(-57, 0);
        $thirdOk = $this->insertProduct(-1, 0);
        $own = $this->insertProduct(9); // ingresó 10, vendió 3 y la edición a 1 no devolvió: debería ser 9
        Stock_details::create(['id_stock' => $this->insertStock(), 'id_product' => $own, 'quantity' => 10]);
        Order_details::create(['id_order' => $this->insertOrder(), 'id_product' => $own, 'quantity' => 1, 'price_unit' => 1, 'price_final' => 1]);
        DB::table('products')->where('id', $own)->update(['stock' => 7]);
        $ownOk = $this->insertProduct(0);

        $this->assertSame(0, Artisan::call('stock:reconcile', ['--dry-run' => true, '--own' => true]));
        $this->assertSame(-57, $this->stock($third));
        $this->assertSame(7, $this->stock($own));

        $this->assertSame(0, Artisan::call('stock:reconcile'));
        $this->assertSame(-1, $this->stock($third));
        $this->assertSame(-1, $this->stock($thirdOk));
        $this->assertSame(7, $this->stock($own)); // sin --own no toca propios

        $this->assertSame(0, Artisan::call('stock:reconcile', ['--own' => true]));
        $this->assertSame(9, $this->stock($own));
        $this->assertSame(0, $this->stock($ownOk));
    }
}
