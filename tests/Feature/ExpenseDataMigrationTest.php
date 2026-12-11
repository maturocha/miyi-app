<?php

namespace Tests\Feature;

use App\Models\Delivery;
use App\Models\Expense;
use App\Services\FinanceDashboardService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * Migración de datos 2026_12_11_100001: deliveries.expenses_amount > 0 pasa a expenses.
 * Criterio: el neto de cada reparto y el total de gastos por mes no cambian.
 */
class ExpenseDataMigrationTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        // Incluye la tabla expenses (migración real); la migración de datos se corre en cada test.
        $this->buildDeliverySchema();

        $this->owner = $this->createUser(3);
    }

    private function runDataMigration(): void
    {
        $this->runMigration('2026_12_11_100001_migrate_delivery_expenses_amount_to_expenses.php', 'MigrateDeliveryExpensesAmountToExpenses');
    }

    private function delivery(string $date, string $amount, ?string $notes = null, string $status = 'closed'): int
    {
        return (int) DB::table('deliveries')->insertGetId([
            'delivery_date' => $date,
            'owner_user_id' => $this->owner,
            'status' => $status,
            'expenses_amount' => $amount,
            'expenses_notes' => $notes,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Pedido entregado con cobro en el reparto (para que el neto tenga ingresos reales). */
    private function collect(int $deliveryId, string $amount): void
    {
        $customer = $this->createCustomer();
        $orderId = (int) DB::table('orders')->insertGetId([
            'id_customer' => $customer,
            'date' => '2026-01-01',
            'total' => $amount,
            'total_bruto' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('delivery_orders')->insert([
            'delivery_id' => $deliveryId,
            'order_id' => $orderId,
            'delivery_status' => 'delivered',
            'collected_amount' => $amount,
            'payment_method' => 'cash',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Neto de cada reparto con el cálculo anterior (cobrado − deliveries.expenses_amount). */
    private function oldNetByDelivery(): array
    {
        $net = [];
        foreach (DB::table('deliveries')->get() as $d) {
            $collected = (float) DB::table('delivery_orders')->where('delivery_id', $d->id)->sum('collected_amount');
            $net[(int) $d->id] = round($collected - (float) $d->expenses_amount, 2);
        }
        return $net;
    }

    /** Total de gastos de repartos por mes con el cálculo anterior (deliveries.expenses_amount). */
    private function oldExpensesByMonth(): array
    {
        $byMonth = [];
        foreach (DB::table('deliveries')->get(['delivery_date', 'expenses_amount']) as $d) {
            $month = substr((string) $d->delivery_date, 0, 7);
            $byMonth[$month] = round(($byMonth[$month] ?? 0) + (float) $d->expenses_amount, 2);
        }
        return $byMonth;
    }

    private function monthRange(string $month): array
    {
        $start = $month.'-01';
        return [$start, date('Y-m-t', strtotime($start))];
    }

    public function test_migration_copies_each_expense_amount_and_keeps_the_legacy_columns(): void
    {
        $a = $this->delivery('2026-02-10', '150.00', '  Nafta y peaje  ');
        $b = $this->delivery('2026-02-20', '0.00', null);
        $c = $this->delivery('2026-03-05', '99.99', '');

        $this->runDataMigration();

        $this->assertSame(2, Expense::count());
        $this->assertSame(0, Expense::where('delivery_id', $b)->count());

        $expenseA = Expense::where('delivery_id', $a)->firstOrFail();
        $this->assertSame('other', $expenseA->category);
        $this->assertSame('cash', $expenseA->payment_method);
        $this->assertSame('2026-02-10', $expenseA->date->format('Y-m-d'));
        $this->assertSame(150.0, (float) $expenseA->amount);
        $this->assertSame('Nafta y peaje', $expenseA->notes);
        $this->assertSame($this->owner, (int) $expenseA->user_id);

        $expenseC = Expense::where('delivery_id', $c)->firstOrFail();
        $this->assertNull($expenseC->notes);

        // Columnas legacy intactas.
        $this->assertSame(150.0, (float) DB::table('deliveries')->where('id', $a)->value('expenses_amount'));
        $this->assertSame('  Nafta y peaje  ', DB::table('deliveries')->where('id', $a)->value('expenses_notes'));
    }

    public function test_migrated_sum_per_delivery_equals_legacy_amount(): void
    {
        $ids = [
            $this->delivery('2026-01-03', '10.50'),
            $this->delivery('2026-01-04', '1234.56'),
            $this->delivery('2026-01-05', '0.01'),
        ];

        $this->runDataMigration();

        foreach ($ids as $id) {
            $legacy = (float) DB::table('deliveries')->where('id', $id)->value('expenses_amount');
            $migrated = (float) Expense::where('delivery_id', $id)->sum('amount');
            $this->assertEquals($legacy, $migrated, 'reparto '.$id);
        }
    }

    public function test_running_the_migration_twice_does_not_duplicate(): void
    {
        $this->delivery('2026-02-10', '150.00', 'una');
        $this->delivery('2026-02-11', '20.00', 'dos');

        $this->runDataMigration();
        $firstCount = Expense::count();
        $firstTotal = (float) Expense::sum('amount');

        $this->runDataMigration();

        $this->assertSame(2, $firstCount);
        $this->assertSame($firstCount, Expense::count());
        $this->assertSame($firstTotal, (float) Expense::sum('amount'));
    }

    public function test_rerun_keeps_expenses_added_after_the_first_run(): void
    {
        $id = $this->delivery('2026-02-10', '150.00');
        $this->runDataMigration();

        Expense::create([
            'date' => '2026-02-10',
            'amount' => 30,
            'category' => 'fuel',
            'payment_method' => 'card',
            'delivery_id' => $id,
            'user_id' => $this->owner,
        ]);

        $this->runDataMigration();

        $this->assertSame(2, Expense::where('delivery_id', $id)->count());
        $this->assertSame(180.0, (float) Expense::where('delivery_id', $id)->sum('amount'));
    }

    public function test_migration_handles_more_than_one_chunk(): void
    {
        $now = now();
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = [
                'delivery_date' => '2026-04-01',
                'owner_user_id' => $this->owner,
                'status' => 'closed',
                'expenses_amount' => 10,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('deliveries')->insert($rows);

        $this->runDataMigration();
        $this->runDataMigration();

        $this->assertSame(501, Expense::count());
        $this->assertSame(5010.0, (float) Expense::sum('amount'));
    }

    public function test_net_per_delivery_and_monthly_expenses_do_not_change_after_migration(): void
    {
        $feb1 = $this->delivery('2026-02-10', '150.00', 'nafta', 'closed');
        $feb2 = $this->delivery('2026-02-25', '40.25', null, 'closed');
        $mar1 = $this->delivery('2026-03-02', '75.00', 'peajes', 'closed');
        $openNow = $this->delivery('2026-03-09', '12.00', 'en curso', 'in_progress');
        $this->delivery('2026-03-09', '0', null, 'finished');

        $this->collect($feb1, '500.00');
        $this->collect($feb2, '200.00');
        $this->collect($mar1, '90.00');
        $this->collect($openNow, '30.00');

        // Cálculo anterior, con las columnas legacy.
        $oldNet = $this->oldNetByDelivery();
        $oldMonthly = $this->oldExpensesByMonth();

        $this->runDataMigration();

        $service = app(FinanceDashboardService::class);

        foreach ($oldNet as $deliveryId => $expectedNet) {
            $delivery = Delivery::findOrFail($deliveryId);
            $legacyExpenses = (float) DB::table('deliveries')->where('id', $deliveryId)->value('expenses_amount');

            $this->assertEquals($expectedNet, round($delivery->net_amount, 2), 'neto reparto '.$deliveryId);
            $this->assertEquals($expectedNet, round((float) $delivery->totals['net'], 2), 'totals.net reparto '.$deliveryId);
            $this->assertEquals($legacyExpenses, round((float) $delivery->totals['expenses'], 2), 'totals.expenses reparto '.$deliveryId);
        }

        foreach ($oldMonthly as $month => $expected) {
            [$from, $to] = $this->monthRange($month);
            $this->assertEquals($expected, round($service->expensesTotal($from, $to, []), 2), 'gastos '.$month);
        }

        // Mes sin gastos: 0 en el nuevo cálculo también.
        [$from, $to] = $this->monthRange('2026-01');
        $this->assertSame(0.0, round($service->expensesTotal($from, $to, []), 2));
    }

    public function test_dashboard_owner_filter_counts_only_that_owners_delivery_expenses(): void
    {
        $other = $this->createUser(3);
        $this->delivery('2026-05-04', '100.00');
        DB::table('deliveries')->insert([
            'delivery_date' => '2026-05-05',
            'owner_user_id' => $other,
            'status' => 'closed',
            'expenses_amount' => 60,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->runDataMigration();
        Expense::create([
            'date' => '2026-05-06',
            'amount' => 25,
            'category' => 'other',
            'payment_method' => 'cash',
            'user_id' => $this->owner,
        ]);

        $service = app(FinanceDashboardService::class);
        // Sin filtro entran también los gastos generales (sin reparto).
        $this->assertSame(185.0, round($service->expensesTotal('2026-05-01', '2026-05-31', []), 2));
        // Con filtro de encargado, los generales no tienen encargado y quedan afuera.
        $this->assertSame(100.0, round($service->expensesTotal('2026-05-01', '2026-05-31', ['owner_user_id' => $this->owner]), 2));
        $this->assertSame(60.0, round($service->expensesTotal('2026-05-01', '2026-05-31', ['owner_user_id' => $other]), 2));
    }

    public function test_each_listed_note_is_copied_with_its_category(): void
    {
        $expected = [
            'fuel' => [
                'gas', 'gas fiorino', 'nafta', 'nafta fiorino', 'combustible', '30 nafta 21 gas',
                '20 nafta 13.2 gas', 'gas 19400, nafta 20000', '9600 gas hoy, 30000 nafta hoy, 16300 gas viernes',
                'nafta moto, gas fiorino, nafta fiorino',
            ],
            'vehicle_maintenance' => ['gomeria fiorino', 'parche fiorino', 'aire gomas', 'liquido frenos', 'oblea ema'],
            'tolls' => ['peaje'],
            'travel' => ['gatorade', 'yogurt emi'],
        ];

        $ids = [];
        foreach ($expected as $category => $notes) {
            foreach ($notes as $note) {
                $ids[$note] = [$category, $this->delivery('2026-03-10', '10.00', $note)];
            }
        }

        $this->runDataMigration();

        foreach ($ids as $note => [$category, $deliveryId]) {
            $this->assertSame($category, Expense::where('delivery_id', $deliveryId)->value('category'), 'nota: '.$note);
        }
    }

    public function test_note_match_is_case_insensitive_and_trims_only_spaces_at_the_edges(): void
    {
        $upper = $this->delivery('2026-03-01', '10.00', 'NAFTA');
        $padded = $this->delivery('2026-03-02', '10.00', '  Gomeria Fiorino  ');
        $accent = $this->delivery('2026-03-03', '10.00', 'Náfta');
        $innerSpaces = $this->delivery('2026-03-04', '10.00', 'nafta  fiorino');
        $partial = $this->delivery('2026-03-05', '10.00', 'nafta y peaje');
        $wildcard = $this->delivery('2026-03-06', '10.00', 'gas_');
        $percent = $this->delivery('2026-03-07', '10.00', '%gas%');

        $this->runDataMigration();

        $this->assertSame('fuel', Expense::where('delivery_id', $upper)->value('category'));
        $this->assertSame('vehicle_maintenance', Expense::where('delivery_id', $padded)->value('category'));
        foreach ([$accent, $innerSpaces, $partial, $wildcard, $percent] as $deliveryId) {
            $this->assertSame('other', Expense::where('delivery_id', $deliveryId)->value('category'), 'reparto '.$deliveryId);
        }
    }

    public function test_expenses_without_notes_or_with_unlisted_notes_are_other(): void
    {
        $noNotes = $this->delivery('2026-03-01', '10.00', null);
        $empty = $this->delivery('2026-03-02', '10.00', '   ');
        $unlisted = $this->delivery('2026-03-03', '10.00', 'cargado a mano');

        $this->runDataMigration();

        $this->assertSame('other', Expense::where('delivery_id', $noNotes)->value('category'));
        $this->assertSame('other', Expense::where('delivery_id', $empty)->value('category'));
        $this->assertSame('other', Expense::where('delivery_id', $unlisted)->value('category'));
    }

    public function test_category_mapping_is_a_pure_function_of_the_stored_note(): void
    {
        $class = 'MigrateDeliveryExpensesAmountToExpenses';
        require_once database_path('migrations/2026_12_11_100001_migrate_delivery_expenses_amount_to_expenses.php');

        $this->assertSame('fuel', $class::categoryForNotes('Nafta'));
        $this->assertSame('tolls', $class::categoryForNotes('peaje'));
        $this->assertSame('other', $class::categoryForNotes(null));
        $this->assertSame('other', $class::categoryForNotes('no existe'));
    }

    public function test_migrated_categories_do_not_change_the_net_or_the_monthly_totals(): void
    {
        $feb = $this->delivery('2026-02-10', '150.00', 'nafta', 'closed');
        $this->delivery('2026-02-11', '20.00', 'otra cosa', 'closed');
        $this->collect($feb, '500.00');

        $oldNet = $this->oldNetByDelivery();
        $oldMonthly = $this->oldExpensesByMonth();

        $this->runDataMigration();

        $this->assertSame('fuel', Expense::where('delivery_id', $feb)->value('category'));
        foreach ($oldNet as $deliveryId => $expectedNet) {
            $this->assertEquals($expectedNet, round(Delivery::findOrFail($deliveryId)->net_amount, 2));
        }
        foreach ($oldMonthly as $month => $expected) {
            [$from, $to] = $this->monthRange($month);
            $this->assertEquals($expected, round(app(FinanceDashboardService::class)->expensesTotal($from, $to, []), 2));
        }
    }
}
