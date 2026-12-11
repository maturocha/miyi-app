<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * GET /finance/expenses: rango por expenses.date, scope, y que las sumas por
 * categoría, mes, medio de pago y scope den el mismo total.
 */
class FinanceExpensesTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $owner;

    /** @var int */
    private $deliveryA;

    /** @var int */
    private $deliveryB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildDeliverySchema();

        $this->owner = $this->createUser(3);
        $this->deliveryA = $this->createDelivery('2026-03-10');
        $this->deliveryB = $this->createDelivery('2026-04-02');

        $this->actingAs(User::findOrFail($this->createUser(1)), 'api');
        $this->seedExpenses();
    }

    private function createDelivery(string $date): int
    {
        return (int) DB::table('deliveries')->insertGetId([
            'delivery_date' => $date,
            'owner_user_id' => $this->owner,
            'status' => 'closed',
            'expenses_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function expense(string $date, float $amount, string $category, string $payment, ?int $deliveryId): void
    {
        Expense::create([
            'date' => $date,
            'amount' => $amount,
            'category' => $category,
            'payment_method' => $payment,
            'delivery_id' => $deliveryId,
            'user_id' => $this->owner,
        ]);
    }

    /**
     * Mezcla de gastos generales y de reparto, dentro y fuera de marzo 2026.
     */
    private function seedExpenses(): void
    {
        // Marzo 2026, general.
        $this->expense('2026-03-01', 100.00, 'utilities', 'transfer', null);
        $this->expense('2026-03-15', 25.50, 'fuel', 'cash', null);
        // Marzo 2026, reparto A (dos gastos del mismo reparto).
        $this->expense('2026-03-10', 60.00, 'fuel', 'cash', $this->deliveryA);
        $this->expense('2026-03-10', 14.25, 'tolls', 'card', $this->deliveryA);
        // Abril 2026, reparto B.
        $this->expense('2026-04-02', 40.00, 'other', 'cash', $this->deliveryB);
        // Fuera de rango (febrero y mayo).
        $this->expense('2026-02-28', 999.00, 'utilities', 'cash', null);
        $this->expense('2026-05-01', 888.00, 'fuel', 'cash', $this->deliveryB);
    }

    private function report(string $query = ''): array
    {
        $response = $this->getJson('/api/v1/finance/expenses?'.$query);
        $response->assertOk();

        return $response->json();
    }

    public function test_total_only_counts_expenses_inside_the_date_range(): void
    {
        $json = $this->report('date_from=2026-03-01&date_to=2026-03-31');

        // 100 + 25.50 + 60 + 14.25 = 199.75 (no entran febrero ni mayo).
        $this->assertSame(199.75, (float) $json['total']);
        $this->assertSame(['date_from' => '2026-03-01', 'date_to' => '2026-03-31'], $json['meta']);
    }

    public function test_range_bounds_are_inclusive_on_expense_date(): void
    {
        $json = $this->report('date_from=2026-02-28&date_to=2026-03-01');

        // 999 (2026-02-28) + 100 (2026-03-01).
        $this->assertSame(1099.0, (float) $json['total']);
    }

    public function test_by_scope_splits_general_and_delivery(): void
    {
        $json = $this->report('date_from=2026-03-01&date_to=2026-04-30');

        $this->assertSame(['general' => 125.5, 'delivery' => 114.25], [
            'general' => (float) $json['by_scope']['general'],
            'delivery' => (float) $json['by_scope']['delivery'],
        ]);
        $this->assertSame(239.75, (float) $json['total']);
    }

    public function test_scope_filter_restricts_totals(): void
    {
        $general = $this->report('date_from=2026-03-01&date_to=2026-04-30&scope=general');
        $this->assertSame(125.5, (float) $general['total']);
        $this->assertSame(0.0, (float) $general['by_scope']['delivery']);
        $this->assertSame(125.5, (float) $general['by_scope']['general']);

        $delivery = $this->report('date_from=2026-03-01&date_to=2026-04-30&scope=delivery');
        $this->assertSame(114.25, (float) $delivery['total']);
        $this->assertSame(0.0, (float) $delivery['by_scope']['general']);
    }

    public function test_delivery_id_filter(): void
    {
        $json = $this->report('date_from=2026-03-01&date_to=2026-04-30&delivery_id='.$this->deliveryA);

        $this->assertSame(74.25, (float) $json['total']);
        $this->assertSame(0.0, (float) $json['by_scope']['general']);
    }

    public function test_by_category_sums_to_total_with_counts_and_labels(): void
    {
        $json = $this->report('date_from=2026-03-01&date_to=2026-04-30');

        $sum = 0.0;
        $byKey = [];
        foreach ($json['by_category'] as $row) {
            $sum += $row['total'];
            $byKey[$row['key']] = $row;
        }

        $this->assertEqualsWithDelta((float) $json['total'], $sum, 0.001);
        $this->assertSame(85.5, (float) $byKey['fuel']['total']);
        $this->assertSame(2, $byKey['fuel']['count']);
        $this->assertSame('Combustible', $byKey['fuel']['label']);
        $this->assertSame('Servicios (luz, internet, teléfono, agua)', $byKey['utilities']['label']);
        $this->assertSame(100.0, (float) $byKey['utilities']['total']);
        // Ordenado de mayor a menor total.
        $this->assertSame('utilities', $json['by_category'][0]['key']);
    }

    public function test_by_month_sums_to_total_in_ascending_order(): void
    {
        $json = $this->report('date_from=2026-03-01&date_to=2026-04-30');

        $this->assertSame([
            ['month' => '2026-03', 'total' => 199.75],
            ['month' => '2026-04', 'total' => 40.0],
        ], array_map(function ($row) {
            return ['month' => $row['month'], 'total' => (float) $row['total']];
        }, $json['by_month']));

        $sum = array_sum(array_column($json['by_month'], 'total'));
        $this->assertEqualsWithDelta((float) $json['total'], $sum, 0.001);
    }

    public function test_by_payment_method_sums_to_total(): void
    {
        $json = $this->report('date_from=2026-03-01&date_to=2026-04-30');

        $byKey = [];
        foreach ($json['by_payment_method'] as $row) {
            $byKey[$row['key']] = (float) $row['total'];
        }

        $this->assertSame(['cash' => 125.5, 'transfer' => 100.0, 'card' => 14.25], [
            'cash' => $byKey['cash'],
            'transfer' => $byKey['transfer'],
            'card' => $byKey['card'],
        ]);
        $this->assertEqualsWithDelta((float) $json['total'], array_sum($byKey), 0.001);
    }

    public function test_empty_range_returns_zeroes_and_empty_breakdowns(): void
    {
        $json = $this->report('date_from=2026-06-01&date_to=2026-06-30');

        $this->assertSame(0.0, (float) $json['total']);
        $this->assertSame([], $json['by_category']);
        $this->assertSame([], $json['by_month']);
        $this->assertSame([], $json['by_payment_method']);
        $this->assertSame(['general' => 0.0, 'delivery' => 0.0], [
            'general' => (float) $json['by_scope']['general'],
            'delivery' => (float) $json['by_scope']['delivery'],
        ]);
    }

    public function test_validates_required_range_and_max_span(): void
    {
        $this->getJson('/api/v1/finance/expenses')->assertStatus(422);
        $this->getJson('/api/v1/finance/expenses?date_from=2026-03-10&date_to=2026-03-01')->assertStatus(422);
        // 366 días de diferencia = 367 inclusive: fuera del tope (365 de diferencia = 366 inclusive: permitido).
        $this->getJson('/api/v1/finance/expenses?date_from=2026-01-01&date_to=2027-01-02')->assertStatus(422);
        $this->getJson('/api/v1/finance/expenses?date_from=2026-01-01&date_to=2026-12-31')->assertOk();
        $this->getJson('/api/v1/finance/expenses?date_from=2026-01-01&date_to=2026-06-30&scope=bogus')->assertStatus(422);
    }

    public function test_response_shape_is_meta_total_breakdowns_and_scope(): void
    {
        $json = $this->report('date_from=2026-03-01&date_to=2026-03-31');

        $this->assertSame(['meta', 'total', 'by_category', 'by_month', 'by_payment_method', 'by_scope'], array_keys($json));
        $this->assertSame(['date_from' => '2026-03-01', 'date_to' => '2026-03-31'], $json['meta']);
        $this->assertSame(['date_from', 'date_to'], array_keys($json['meta']));
    }

    public function test_old_analytics_route_is_removed(): void
    {
        $this->getJson('/api/v1/analytics/expenses?date_from=2026-03-01&date_to=2026-03-31')->assertStatus(404);
    }

    public function test_range_is_required_and_to_cannot_be_before_from(): void
    {
        $this->getJson('/api/v1/finance/expenses?date_from=2026-03-01')->assertStatus(422);
        $this->getJson('/api/v1/finance/expenses?date_to=2026-03-01')->assertStatus(422);
        $this->getJson('/api/v1/finance/expenses?date_from=2026-03-10&date_to=2026-03-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_to');
    }

    public function test_forbidden_for_repartidor_and_allowed_for_ventas(): void
    {
        $this->actingAs(User::findOrFail($this->owner), 'api');
        $this->getJson('/api/v1/finance/expenses?date_from=2026-03-01&date_to=2026-03-31')->assertStatus(403);

        $this->actingAs(User::findOrFail($this->createUser(2)), 'api');
        $this->getJson('/api/v1/finance/expenses?date_from=2026-03-01&date_to=2026-03-31')->assertOk();
    }

    public function test_query_count_does_not_grow_with_the_number_of_expenses(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->report('date_from=2026-03-01&date_to=2026-04-30');
        $small = count(DB::getQueryLog());

        for ($i = 0; $i < 30; $i++) {
            $this->expense('2026-03-'.str_pad((string) (($i % 28) + 1), 2, '0', STR_PAD_LEFT), 1.0, 'supplies', 'cash', $i % 2 ? $this->deliveryA : null);
        }

        DB::flushQueryLog();
        $this->report('date_from=2026-03-01&date_to=2026-04-30');
        $large = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($small, $large);
    }
}
