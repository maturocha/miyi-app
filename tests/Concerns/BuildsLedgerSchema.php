<?php

namespace Tests\Concerns;

use App\Models\Enums\AccountEntryDirection;
use App\Models\Enums\AccountEntryValidationStatus;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El esquema base (users, customers, orders...) no está en database/migrations
 * (viene de un dump previo a las migraciones). Para los tests se arma un esquema
 * mínimo con las columnas reales que usan estos endpoints, y account_entries se
 * crea con su migración real.
 */
trait BuildsLedgerSchema
{
    protected function buildLedgerSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('email');
            $table->string('cel')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->unsignedInteger('role_id')->nullable();
            $table->timestamp('last_signin')->nullable();
            $table->text('auth_token')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->increments('id');
            $table->string('cuit')->nullable();
            $table->string('name');
            $table->string('fullname')->nullable();
            $table->string('email')->nullable();
            $table->string('address');
            $table->string('time_visit')->nullable();
            $table->string('lat')->nullable();
            $table->string('long')->nullable();
            $table->string('cellphone');
            $table->string('telephone')->nullable();
            $table->date('birthday')->nullable();
            $table->unsignedInteger('id_neighborhood')->nullable();
            $table->char('type', 191)->default('mayorista');
            $table->decimal('current_balance', 12, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('id_customer');
            $table->unsignedInteger('id_user')->nullable();
            $table->date('date');
            $table->decimal('total', 12, 2)->default(0);
            $table->decimal('discount', 5, 2)->default(0);
            // DOUBLE sin precisión, como en producción tras 2026_11_28_100000.
            $table->double('total_bruto')->default(0);
            $table->double('delivery_cost')->default(0);
            // Columna base de producción (no está en las migraciones); la migración de status la ubica AFTER esta columna.
            $table->enum('payment_method', ['deb', 'cred', 'trans', 'ef', 'mp', 'otro'])->nullable();
            $table->timestamps();
        });

        Schema::create('order_details', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('id_order');
            $table->unsignedInteger('id_product');
            $table->decimal('price_final', 12, 2)->default(0);
            $table->decimal('discount', 5, 2)->default(0);
        });

        $this->runMigration('2026_02_28_100000_create_account_entries_table.php', 'CreateAccountEntriesTable');
        $this->runMigration('2026_02_28_100001_create_account_entry_payment_methods_table.php', 'CreateAccountEntryPaymentMethodsTable');
        $this->runMigration('2026_09_27_100000_add_source_index_to_account_entries_table.php', 'AddSourceIndexToAccountEntriesTable');

        // La migración real usa collation ascii_bin (MySQL); en SQLite basta la columna.
        Schema::table('account_entries', function (Blueprint $table) {
            $table->string('idempotency_key', 64)->nullable();
        });
    }

    /**
     * Ubicación del cliente (barrio/zona) y repartos, para los endpoints que
     * exponen el reparto de un pedido. Repartos con sus migraciones reales.
     */
    protected function buildDeliverySchema(): void
    {
        Schema::create('zones', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('neighborhoods', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->unsignedInteger('id_zone')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $this->runMigration('2026_02_07_100000_create_deliveries_table.php', 'CreateDeliveriesTable');
        $this->runMigration('2026_02_07_100001_create_delivery_orders_table.php', 'CreateDeliveryOrdersTable');
        $this->runMigration('2026_02_23_100003_create_delivery_order_payments_table.php', 'CreateDeliveryOrderPaymentsTable');
        // GET /deliveries/{id} y el listado leen gastos: la tabla va con los repartos.
        $this->buildExpensesSchema();
    }

    /**
     * Columnas y tablas que usan las líneas de pedido completas
     * (OrderDetailsResource): categorías, producto con categoría/tipo,
     * promociones y los campos de order_details que expone el resource.
     */
    protected function buildOrderLinesSchema(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('id_category')->nullable();
            $table->string('type_product')->nullable();
            $table->string('code_miyi')->nullable();
            $table->softDeletes();
        });

        Schema::create('promotions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('type')->nullable();
        });

        Schema::table('order_details', function (Blueprint $table) {
            $table->unsignedBigInteger('promotion_id')->nullable();
            $table->text('promotion_snapshot')->nullable();
            $table->decimal('quantity', 10, 2)->default(1);
            $table->decimal('price_unit', 12, 2)->default(0);
            $table->decimal('weight', 10, 3)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Catálogo con precios, movimientos de stock e historial de precios
     * (product_prices con sus migraciones reales). Requiere buildLedgerSchema()
     * y buildOrderLinesSchema(). Columnas de products/stock_details como en
     * producción (sin triggers: SQLite no tiene los de MariaDB).
     */
    protected function buildStockSchema(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('key')->nullable();
            $table->timestamps();
        });
        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'Admin', 'key' => 'admin'],
            ['id' => 2, 'name' => 'Repartidor', 'key' => 'delivery'],
            ['id' => 4, 'name' => 'Administración', 'key' => 'administracion'],
        ]);

        Schema::table('products', function (Blueprint $table) {
            $table->string('barcode')->nullable();
            $table->string('description')->nullable();
            $table->double('price_unit', 8, 2)->default(0);
            $table->decimal('interval_quantity', 4, 2)->default(1);
            $table->integer('stock')->default(0);
            $table->boolean('own_product')->default(true);
            $table->boolean('no_stock')->default(false);
            $table->double('price_purchase', 8, 2)->default(0);
            $table->double('percentage_may', 4, 2)->nullable();
            $table->double('percentage_min', 4, 2)->nullable();
            $table->double('price_min', 8, 2)->default(0);
            $table->double('bulto')->default(1);
            $table->boolean('show_store')->default(true);
            $table->integer('min_stock')->default(10);
            $table->timestamps();
        });

        Schema::table('promotions', function (Blueprint $table) {
            $table->text('params')->nullable();
            $table->integer('priority')->default(0);
            $table->boolean('exclusive')->default(false);
            $table->boolean('is_active')->default(true);
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
        });

        Schema::create('promotion_products', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('promotion_id');
            $table->unsignedInteger('product_id');
        });

        Schema::create('images', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('id_product');
            $table->string('path');
            $table->timestamps();
        });

        Schema::create('providers', function (Blueprint $table) {
            $table->increments('id');
            $table->string('fullname');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('stocks', function (Blueprint $table) {
            $table->increments('id');
            $table->date('date');
            $table->unsignedInteger('id_user');
            $table->string('type');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_details', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('id_stock');
            $table->unsignedInteger('id_product');
            $table->integer('quantity');
            $table->timestamps();
            $table->double('price_purchase', 8, 2)->nullable();
            $table->date('due_date')->nullable();
            $table->string('bulto_reference')->nullable();
            $table->unsignedInteger('id_provider')->nullable();
        });

        $this->runMigration('2026_12_01_100000_create_product_prices_table.php', 'CreateProductPricesTable');
        $this->runMigration('2026_12_01_100001_add_update_base_price_to_stock_details_table.php', 'AddUpdateBasePriceToStockDetailsTable');
        // No-op en SQLite (el trigger solo existe en MariaDB); se corre para que no falle.
        $this->runMigration('2026_12_01_100002_drop_tr_update_purchase_price_af_stock_trigger.php', 'DropTrUpdatePurchasePriceAfStockTrigger');
    }

    /**
     * Costo por línea (rentabilidad): orders.status y order_details.cost_unit
     * con sus migraciones reales. Requiere buildLedgerSchema(),
     * buildOrderLinesSchema() y buildStockSchema().
     */
    protected function buildOrderCostSchema(): void
    {
        $this->runMigration('2026_02_07_100002_add_status_to_orders_table.php', 'AddStatusToOrdersTable');
        $this->runMigration('2026_12_06_100000_add_cost_unit_to_order_details_table.php', 'AddCostUnitToOrderDetailsTable');
    }

    /**
     * Tabla expenses con su migración real (requiere buildDeliverySchema antes).
     */
    protected function buildExpensesSchema(): void
    {
        $this->runMigration('2026_12_11_100000_create_expenses_table.php', 'CreateExpensesTable');
    }

    protected function runMigration(string $file, string $class): void
    {
        require_once database_path('migrations/'.$file);
        (new $class())->up();
    }

    protected function createUser(int $roleId = 1): int
    {
        return DB::table('users')->insertGetId([
            'name' => 'Admin '.$roleId,
            'email' => 'admin'.$roleId.'.'.uniqid().'@example.test',
            'password' => 'x',
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function createCustomer(string $name = 'Cliente'): int
    {
        return DB::table('customers')->insertGetId([
            'name' => $name,
            'address' => 'Calle 1',
            'cellphone' => '000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Inserta un movimiento sin pasar por el observer (el test controla id y fecha).
     */
    protected function createEntry(int $customerId, string $direction, string $amount, string $occurredAt, string $status = AccountEntryValidationStatus::VALIDATED, ?int $id = null): int
    {
        $row = [
            'customer_id' => $customerId,
            'type' => $direction === AccountEntryDirection::DEBIT ? 'charge' : 'payment',
            'direction' => $direction,
            'amount' => $amount,
            'occurred_at' => $occurredAt,
            'source_type' => 'manual',
            'validation_status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if ($id !== null) {
            $row['id'] = $id;
        }

        return (int) DB::table('account_entries')->insertGetId($row);
    }
}
