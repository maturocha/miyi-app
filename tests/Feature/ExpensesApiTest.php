<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * API del módulo de gastos v1: CRUD, filtros con meta.total_amount, reglas de permisos
 * (reparto cerrado y gastos generales) y los campos de gasto en GET /deliveries/{id}.
 */
class ExpensesApiTest extends TestCase
{
    use BuildsLedgerSchema;

    private const ADMIN = 1;
    private const VENTAS = 2;
    private const REPARTIDOR = 3;
    private const ADMINISTRACION = 4;

    /** @var int */
    private $owner;

    /** @var int */
    private $otherRepartidor;

    /** @var int */
    private $openDelivery;

    /** @var int */
    private $closedDelivery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildDeliverySchema();

        $this->owner = $this->createUser(self::REPARTIDOR);
        $this->otherRepartidor = $this->createUser(self::REPARTIDOR);

        $this->openDelivery = $this->createDelivery('in_progress', '2026-03-10', $this->owner);
        $this->closedDelivery = $this->createDelivery('closed', '2026-03-11', $this->owner);

        $this->asUser($this->createUser(self::ADMIN));
    }

    private function asUser(int $userId): void
    {
        $this->actingAs(User::findOrFail($userId), 'api');
    }

    private function createDelivery(string $status, string $date, int $ownerId): int
    {
        return (int) DB::table('deliveries')->insertGetId([
            'delivery_date' => $date,
            'owner_user_id' => $ownerId,
            'status' => $status,
            'expenses_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'date' => '2026-03-10',
            'amount' => 150.5,
            'category' => 'fuel',
            'payment_method' => 'cash',
            'notes' => 'Nafta ruta',
        ], $overrides);
    }

    private function createExpense(array $attributes): Expense
    {
        return Expense::create(array_merge([
            'date' => '2026-03-10',
            'amount' => 100,
            'category' => 'other',
            'payment_method' => 'cash',
            'user_id' => $this->owner,
        ], $attributes));
    }

    public function test_categories_endpoint_returns_fixed_keys_and_labels(): void
    {
        $response = $this->getJson('/api/v1/expense-categories');

        $response->assertOk();
        $this->assertSame([
            ['key' => 'fuel', 'label' => 'Combustible'],
            ['key' => 'tolls', 'label' => 'Peajes y cochera'],
            ['key' => 'travel', 'label' => 'Viáticos'],
            ['key' => 'vehicle_maintenance', 'label' => 'Mantenimiento de vehículos'],
            ['key' => 'utilities', 'label' => 'Servicios (luz, internet, teléfono, agua)'],
            ['key' => 'staff', 'label' => 'Personal (sueldos y changas)'],
            ['key' => 'accounting', 'label' => 'Contador y honorarios'],
            ['key' => 'software', 'label' => 'Sistemas y software'],
            ['key' => 'taxes', 'label' => 'Impuestos (monotributo, IIBB, patentes)'],
            ['key' => 'bank_fees', 'label' => 'Comisiones bancarias y Mercado Pago'],
            ['key' => 'insurance', 'label' => 'Seguros'],
            ['key' => 'supplies', 'label' => 'Insumos y embalaje'],
            ['key' => 'other', 'label' => 'Otros'],
        ], $response->json('data'));
    }

    public function test_store_rejects_the_removed_category_keys(): void
    {
        foreach (['rent', 'maintenance', 'salaries'] as $oldKey) {
            $this->postJson('/api/v1/expenses', $this->payload(['category' => $oldKey]))->assertStatus(422);
        }
    }

    public function test_admin_creates_general_expense_with_resource_shape(): void
    {
        $response = $this->postJson('/api/v1/expenses', $this->payload());

        $response->assertStatus(201);
        $response->assertJsonPath('data.amount', 150.5);
        $response->assertJsonPath('data.category', 'fuel');
        $response->assertJsonPath('data.category_label', 'Combustible');
        $response->assertJsonPath('data.payment_method', 'cash');
        $response->assertJsonPath('data.delivery_id', null);
        $response->assertJsonPath('data.delivery', null);
        $response->assertJsonPath('data.user.id', $this->asAdminId());
        $response->assertJsonPath('data.date', '2026-03-10');
        $this->assertDatabaseHas('expenses', ['category' => 'fuel', 'delivery_id' => null]);
    }

    private function asAdminId(): int
    {
        return (int) auth('api')->id();
    }

    public function test_store_validates_amount_category_payment_method_and_delivery(): void
    {
        $this->postJson('/api/v1/expenses', $this->payload(['amount' => 0]))->assertStatus(422);
        $this->postJson('/api/v1/expenses', $this->payload(['amount' => -5]))->assertStatus(422);
        $this->postJson('/api/v1/expenses', $this->payload(['category' => 'nope']))->assertStatus(422);
        $this->postJson('/api/v1/expenses', $this->payload(['payment_method' => 'bitcoin']))->assertStatus(422);
        $this->postJson('/api/v1/expenses', $this->payload(['date' => '10/03/2026']))->assertStatus(422);
        $this->postJson('/api/v1/expenses', $this->payload(['delivery_id' => 999999]))->assertStatus(422);
        $this->assertSame(0, Expense::count());
    }

    public function test_expense_in_open_delivery_shows_delivery_and_is_counted_in_its_totals(): void
    {
        $response = $this->postJson('/api/v1/expenses', $this->payload([
            'delivery_id' => $this->openDelivery,
        ]));

        $response->assertStatus(201);
        $response->assertJsonPath('data.delivery.id', $this->openDelivery);
        $response->assertJsonPath('data.delivery.date', '2026-03-10');

        $show = $this->getJson('/api/v1/deliveries/'.$this->openDelivery);
        $show->assertOk();
        $show->assertJsonPath('data.expenses_total', 150.5);
        $show->assertJsonPath('data.expenses_amount', 150.5);
        $show->assertJsonPath('data.totals.expenses', 150.5);
        $show->assertJsonPath('data.totals.net', -150.5);
        $show->assertJsonPath('data.expenses.0.category_label', 'Combustible');
        $show->assertJsonPath('data.expenses.0.delivery.id', $this->openDelivery);
        $show->assertJsonPath('data.expenses.0.user.id', $this->asAdminId());
    }

    public function test_one_delivery_can_have_many_expenses_and_total_sums_them(): void
    {
        $this->postJson('/api/v1/expenses', $this->payload([
            'delivery_id' => $this->openDelivery,
            'amount' => 100,
            'category' => 'fuel',
            'notes' => 'Nafta',
        ]))->assertStatus(201);
        $this->postJson('/api/v1/expenses', $this->payload([
            'delivery_id' => $this->openDelivery,
            'amount' => 45.5,
            'category' => 'tolls',
            'payment_method' => 'card',
            'notes' => null,
        ]))->assertStatus(201);

        $show = $this->getJson('/api/v1/deliveries/'.$this->openDelivery);
        $show->assertOk();
        $this->assertCount(2, $show->json('data.expenses'));
        $show->assertJsonPath('data.expenses_total', 145.5);
        $show->assertJsonPath('data.expenses_amount', 145.5);
        $show->assertJsonPath('data.totals.expenses', 145.5);
        $show->assertJsonPath('data.expenses.0.notes', 'Nafta');
        $show->assertJsonPath('data.expenses.1.notes', null);
        $show->assertJsonPath('data.expenses.1.payment_method', 'card');
    }

    public function test_update_and_delete_expense(): void
    {
        $expense = $this->createExpense(['amount' => 40, 'category' => 'other']);

        $this->putJson('/api/v1/expenses/'.$expense->id, ['amount' => 75.25, 'category' => 'utilities'])
            ->assertOk()
            ->assertJsonPath('data.amount', 75.25)
            ->assertJsonPath('data.category_label', 'Servicios (luz, internet, teléfono, agua)');

        $this->putJson('/api/v1/expenses/'.$expense->id, ['amount' => 0])->assertStatus(422);

        $this->deleteJson('/api/v1/expenses/'.$expense->id)->assertStatus(204);
        $this->assertNull(Expense::find($expense->id));
    }

    public function test_index_total_amount_is_for_full_filter_not_only_the_page(): void
    {
        $this->createExpense(['date' => '2026-03-01', 'amount' => 10, 'category' => 'fuel']);
        $this->createExpense(['date' => '2026-03-02', 'amount' => 20, 'category' => 'fuel']);
        $this->createExpense(['date' => '2026-03-03', 'amount' => 30, 'category' => 'fuel']);
        $this->createExpense(['date' => '2026-03-04', 'amount' => 40, 'category' => 'utilities']);
        $this->createExpense(['date' => '2026-04-01', 'amount' => 500, 'category' => 'fuel']);

        $response = $this->getJson('/api/v1/expenses?from=2026-03-01&to=2026-03-31&category=fuel&per_page=2');

        $response->assertOk();
        $this->assertCount(2, $response->json('data'));
        $this->assertSame(3, $response->json('meta.total'));
        $this->assertSame(60.0, (float) $response->json('meta.total_amount'));
        $this->assertSame(2, $response->json('meta.per_page'));
    }

    public function test_index_scope_general_and_delivery_and_delivery_id(): void
    {
        $this->createExpense(['amount' => 10]);
        $this->createExpense(['amount' => 20, 'delivery_id' => $this->openDelivery]);
        $this->createExpense(['amount' => 30, 'delivery_id' => $this->closedDelivery]);

        $general = $this->getJson('/api/v1/expenses?scope=general');
        $this->assertSame(10.0, (float) $general->json('meta.total_amount'));
        $this->assertSame(1, $general->json('meta.total'));

        $delivery = $this->getJson('/api/v1/expenses?scope=delivery');
        $this->assertSame(50.0, (float) $delivery->json('meta.total_amount'));
        $this->assertSame(2, $delivery->json('meta.total'));

        $all = $this->getJson('/api/v1/expenses?scope=all');
        $this->assertSame(60.0, (float) $all->json('meta.total_amount'));

        $oneDelivery = $this->getJson('/api/v1/expenses?delivery_id='.$this->closedDelivery);
        $this->assertSame(30.0, (float) $oneDelivery->json('meta.total_amount'));
        $this->assertSame($this->closedDelivery, $oneDelivery->json('data.0.delivery_id'));
    }

    public function test_index_filters_by_payment_method_and_validates_scope(): void
    {
        $this->createExpense(['amount' => 10, 'payment_method' => 'transfer']);
        $this->createExpense(['amount' => 25, 'payment_method' => 'cash']);

        $response = $this->getJson('/api/v1/expenses?payment_method=transfer');
        $this->assertSame(10.0, (float) $response->json('meta.total_amount'));

        $this->getJson('/api/v1/expenses?scope=bogus')->assertStatus(422);
        $this->getJson('/api/v1/expenses?category=bogus')->assertStatus(422);
    }

    public function test_index_is_forbidden_for_repartidor(): void
    {
        $this->asUser($this->owner);
        $this->getJson('/api/v1/expenses')->assertStatus(403);
    }

    public function test_index_is_allowed_for_ventas_and_administracion(): void
    {
        $this->asUser($this->createUser(self::VENTAS));
        $this->getJson('/api/v1/expenses')->assertOk();

        $this->asUser($this->createUser(self::ADMINISTRACION));
        $this->getJson('/api/v1/expenses')->assertOk();
    }

    public function test_closed_delivery_expenses_only_admin_can_create(): void
    {
        $payload = $this->payload(['delivery_id' => $this->closedDelivery]);

        $this->asUser($this->createUser(self::ADMIN));
        $this->postJson('/api/v1/expenses', $payload)->assertStatus(201);

        foreach ([self::REPARTIDOR, self::ADMINISTRACION, self::VENTAS] as $role) {
            $this->asUser($this->createUser($role));
            $this->postJson('/api/v1/expenses', $payload)->assertStatus(403);
        }

        // El encargado del reparto tampoco, aunque sea repartidor.
        $this->asUser($this->owner);
        $this->postJson('/api/v1/expenses', $payload)->assertStatus(403);
    }

    public function test_closed_delivery_expenses_only_admin_can_update_and_delete(): void
    {
        $expense = $this->createExpense(['delivery_id' => $this->closedDelivery]);

        $this->asUser($this->createUser(self::ADMINISTRACION));
        $this->putJson('/api/v1/expenses/'.$expense->id, ['amount' => 5])->assertStatus(403);
        $this->deleteJson('/api/v1/expenses/'.$expense->id)->assertStatus(403);

        $this->asUser($this->owner);
        $this->putJson('/api/v1/expenses/'.$expense->id, ['amount' => 5])->assertStatus(403);
        $this->deleteJson('/api/v1/expenses/'.$expense->id)->assertStatus(403);

        $this->asUser($this->createUser(self::ADMIN));
        $this->putJson('/api/v1/expenses/'.$expense->id, ['amount' => 5])->assertOk();
        $this->deleteJson('/api/v1/expenses/'.$expense->id)->assertStatus(204);
    }

    public function test_moving_expense_into_closed_delivery_requires_admin(): void
    {
        $expense = $this->createExpense(['delivery_id' => $this->openDelivery]);

        $this->asUser($this->owner);
        $this->putJson('/api/v1/expenses/'.$expense->id, ['delivery_id' => $this->closedDelivery])->assertStatus(403);
        $this->assertSame($this->openDelivery, (int) $expense->fresh()->delivery_id);

        $this->asUser($this->createUser(self::ADMIN));
        $this->putJson('/api/v1/expenses/'.$expense->id, ['delivery_id' => $this->closedDelivery])->assertOk();
    }

    public function test_general_expenses_follow_module_roles(): void
    {
        $payload = $this->payload();

        $this->asUser($this->owner);
        $this->postJson('/api/v1/expenses', $payload)->assertStatus(403);

        $this->asUser($this->createUser(self::VENTAS));
        $this->postJson('/api/v1/expenses', $payload)->assertStatus(403);

        $this->asUser($this->createUser(self::ADMINISTRACION));
        $this->postJson('/api/v1/expenses', $payload)->assertStatus(201);
    }

    public function test_open_delivery_expenses_follow_delivery_rules(): void
    {
        $payload = $this->payload(['delivery_id' => $this->openDelivery]);

        // Privilegiados (admin, repartidor, administración) pueden en reparto abierto.
        $this->asUser($this->otherRepartidor);
        $this->postJson('/api/v1/expenses', $payload)->assertStatus(201);

        $this->asUser($this->createUser(self::VENTAS));
        $this->postJson('/api/v1/expenses', $payload)->assertStatus(403);
    }

    public function test_legacy_put_deliveries_expenses_is_gone(): void
    {
        $this->putJson('/api/v1/deliveries/'.$this->openDelivery.'/expenses', [
            'expenses_amount' => 99,
        ])->assertStatus(410);

        $this->assertSame(0.0, (float) DB::table('deliveries')->where('id', $this->openDelivery)->value('expenses_amount'));
    }

    public function test_deliveries_index_exposes_expenses_total_and_amount(): void
    {
        $this->createExpense(['amount' => 12.5, 'delivery_id' => $this->openDelivery]);
        $this->createExpense(['amount' => 7.5, 'delivery_id' => $this->openDelivery]);

        $response = $this->getJson('/api/v1/deliveries');
        $response->assertOk();

        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertSame(20.0, (float) $rows[$this->openDelivery]['expenses_total']);
        $this->assertSame(20.0, (float) $rows[$this->openDelivery]['expenses_amount']);
        $this->assertSame(0.0, (float) $rows[$this->closedDelivery]['expenses_total']);
    }

    public function test_deleting_delivery_removes_its_expenses(): void
    {
        $expense = $this->createExpense(['delivery_id' => $this->openDelivery]);

        DB::table('deliveries')->where('id', $this->openDelivery)->delete();

        $this->assertNull(Expense::find($expense->id));
    }
}
