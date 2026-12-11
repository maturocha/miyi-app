<?php

namespace Tests\Feature;

use App\Models\Expense;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * Migración de datos 2026_12_11_100002: reclasifica los gastos de reparto copiados
 * (category = other) según su nota exacta (LOWER(TRIM(notes))).
 */
class ExpenseReclassificationTest extends TestCase
{
    use BuildsLedgerSchema;

    private const MIGRATION_FILE = '2026_12_11_100002_reclassify_migrated_delivery_expenses.php';
    private const MIGRATION_CLASS = 'ReclassifyMigratedDeliveryExpenses';

    /** @var int */
    private $owner;

    /** @var int */
    private $deliveryId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildDeliverySchema();

        $this->owner = $this->createUser(3);
        $this->deliveryId = (int) DB::table('deliveries')->insertGetId([
            'delivery_date' => '2026-03-10',
            'owner_user_id' => $this->owner,
            'status' => 'closed',
            'expenses_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function migration()
    {
        require_once database_path('migrations/'.self::MIGRATION_FILE);
        $class = self::MIGRATION_CLASS;

        return new $class();
    }

    private function up(): void
    {
        $this->migration()->up();
    }

    private function down(): void
    {
        $this->migration()->down();
    }

    /** Gasto de reparto, por defecto category = other (como lo deja la migración de datos). */
    private function expense(?string $notes, string $category = 'other', bool $general = false): Expense
    {
        return Expense::create([
            'date' => '2026-03-10',
            'amount' => 10,
            'category' => $category,
            'payment_method' => 'cash',
            'notes' => $notes,
            'delivery_id' => $general ? null : $this->deliveryId,
            'user_id' => $this->owner,
        ]);
    }

    private function categoryOf(Expense $expense): string
    {
        return (string) DB::table('expenses')->where('id', $expense->id)->value('category');
    }

    public function test_every_listed_note_is_reclassified_to_its_category(): void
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

        $rows = [];
        foreach ($expected as $category => $notes) {
            foreach ($notes as $note) {
                $rows[] = [$category, $note, $this->expense($note)];
            }
        }

        $this->up();

        foreach ($rows as [$category, $note, $expense]) {
            $this->assertSame($category, $this->categoryOf($expense), 'nota: '.$note);
        }
    }

    public function test_match_ignores_case_and_surrounding_spaces_only(): void
    {
        $nafta = $this->expense('  NAFTA  ');
        $gomeria = $this->expense("\tGomeria Fiorino ");
        $peaje = $this->expense('Peaje');

        $this->up();

        $this->assertSame('fuel', $this->categoryOf($nafta));
        // Tab no es espacio para TRIM de SQL: queda sin reclasificar (igualdad exacta).
        $this->assertSame('other', $this->categoryOf($gomeria));
        $this->assertSame('tolls', $this->categoryOf($peaje));
    }

    public function test_notes_that_are_not_an_exact_match_stay_other(): void
    {
        $partial = $this->expense('nafta y peaje');
        $extraWord = $this->expense('gas fiorino extra');
        $accent = $this->expense('náfta');
        $innerSpaces = $this->expense('nafta  fiorino');
        $wildcard = $this->expense('gas_');
        $percent = $this->expense('%gas%');
        $empty = $this->expense('   ');

        $this->up();

        foreach ([$partial, $extraWord, $accent, $innerSpaces, $wildcard, $percent, $empty] as $expense) {
            $this->assertSame('other', $this->categoryOf($expense), 'nota: '.$expense->notes);
        }
    }

    public function test_rows_with_null_notes_stay_other(): void
    {
        $expense = $this->expense(null);

        $this->up();

        $this->assertSame('other', $this->categoryOf($expense));
    }

    public function test_does_not_touch_other_categories_even_with_a_listed_note(): void
    {
        $taxes = $this->expense('nafta', 'taxes');
        $supplies = $this->expense('peaje', 'supplies');
        $alreadyFuel = $this->expense('gas', 'fuel');
        $loadedByUser = $this->expense('gas', 'fuel');

        $this->up();

        $this->assertSame('taxes', $this->categoryOf($taxes));
        $this->assertSame('supplies', $this->categoryOf($supplies));
        $this->assertSame('fuel', $this->categoryOf($alreadyFuel));
        $this->assertSame('fuel', $this->categoryOf($loadedByUser));
    }

    public function test_general_expenses_without_delivery_are_not_touched(): void
    {
        $general = $this->expense('nafta', 'other', true);
        $generalPeaje = $this->expense('peaje', 'other', true);

        $this->up();

        $this->assertNull($general->fresh()->delivery_id);
        $this->assertSame('other', $this->categoryOf($general));
        $this->assertSame('other', $this->categoryOf($generalPeaje));
    }

    public function test_running_twice_changes_nothing_the_second_time(): void
    {
        $nafta = $this->expense('nafta');
        $other = $this->expense('no está en la lista');

        $this->up();
        $stamp = DB::table('expenses')->where('id', $nafta->id)->value('updated_at');

        $this->up();

        $this->assertSame('fuel', $this->categoryOf($nafta));
        $this->assertSame('other', $this->categoryOf($other));
        $this->assertSame($stamp, DB::table('expenses')->where('id', $nafta->id)->value('updated_at'));
        $this->assertSame(2, Expense::count());
    }

    public function test_handles_more_than_one_chunk(): void
    {
        $now = now();
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = [
                'date' => '2026-04-01',
                'amount' => 1,
                'category' => 'other',
                'payment_method' => 'cash',
                'notes' => $i % 2 === 0 ? 'nafta' : 'sin match',
                'delivery_id' => $this->deliveryId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('expenses')->insert($rows);

        $this->up();

        $this->assertSame(251, Expense::where('category', 'fuel')->count());
        $this->assertSame(250, Expense::where('category', 'other')->count());
    }

    public function test_down_reverts_only_the_rows_this_migration_can_have_touched(): void
    {
        $migratedFuel = $this->expense('gas fiorino');
        $migratedTolls = $this->expense('peaje');
        $migratedTravel = $this->expense('gatorade');
        $migratedMaintenance = $this->expense('oblea ema');
        $notListed = $this->expense('nafta y peaje');
        $general = $this->expense('gas fiorino', 'other', true);
        $taxesWithNote = $this->expense('peaje', 'taxes');

        $this->up();
        // Gasto cargado desde la app después de la migración, con una nota que no está en la lista.
        $loadedLater = $this->expense('cargado después', 'fuel');
        $generalFuel = $this->expense('gas fiorino', 'fuel', true);

        $this->down();

        $this->assertSame('other', $this->categoryOf($migratedFuel));
        $this->assertSame('other', $this->categoryOf($migratedTolls));
        $this->assertSame('other', $this->categoryOf($migratedTravel));
        $this->assertSame('other', $this->categoryOf($migratedMaintenance));
        $this->assertSame('other', $this->categoryOf($notListed));
        $this->assertSame('other', $this->categoryOf($general));
        $this->assertSame('taxes', $this->categoryOf($taxesWithNote));
        $this->assertSame('fuel', $this->categoryOf($loadedLater));
        $this->assertSame('fuel', $this->categoryOf($generalFuel));
    }

    public function test_up_after_down_reclassifies_again(): void
    {
        $nafta = $this->expense('nafta');

        $this->up();
        $this->down();
        $this->assertSame('other', $this->categoryOf($nafta));

        $this->up();
        $this->assertSame('fuel', $this->categoryOf($nafta));
    }
}
