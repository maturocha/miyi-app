<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Enums\OrderStatus;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * Sorteos v1: participantes por meses de pedido (orders.date, sin cancelados,
 * sin clientes borrados, sin duplicados) y sorteo de ganadores distintos.
 */
class RafflesApiTest extends TestCase
{
    use BuildsLedgerSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->runMigration('2026_02_07_100002_add_status_to_orders_table.php', 'AddStatusToOrdersTable');
        Schema::create('neighborhoods', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->unsignedInteger('id_zone')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $this->actingAs(User::findOrFail($this->createUser(1)), 'api');
    }

    private function customer(string $name, array $attrs = []): int
    {
        $id = $this->createCustomer($name);
        if ($attrs) {
            DB::table('customers')->where('id', $id)->update($attrs);
        }

        return $id;
    }

    private function order(int $customerId, string $date, string $status = OrderStatus::DELIVERED): int
    {
        return (int) DB::table('orders')->insertGetId([
            'id_customer' => $customerId,
            'date' => $date,
            'total' => 100,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function participants(array $query = ['year' => 2026, 'months' => [11, 12]])
    {
        return $this->getJson('/api/v1/raffles/participants?' . http_build_query($query));
    }

    public function test_requires_authentication(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/raffles/participants?year=2026&months[]=11')->assertStatus(401);
        $this->postJson('/api/v1/raffles/run', ['year' => 2026, 'months' => [11], 'winners' => 1])->assertStatus(401);
    }

    public function test_filters_by_months_and_year(): void
    {
        $nov = $this->customer('Ana Gómez');
        $dec = $this->customer('Bruno Díaz');
        $oct = $this->customer('Carla Ruiz');
        $prevYear = $this->customer('Diego Sosa');
        $edges = $this->customer('Eva Luna');

        $this->order($nov, '2026-11-15');
        $this->order($dec, '2026-12-31');
        $this->order($oct, '2026-10-31');
        $this->order($prevYear, '2025-11-15');
        $this->order($edges, '2026-11-01');
        $this->order($edges, '2027-01-01');

        $res = $this->participants()->assertOk();

        $this->assertSame([$nov, $dec, $edges], array_column($res->json('data'), 'id'));
        $this->assertSame(3, $res->json('total'));
    }

    public function test_excludes_cancelled_orders_but_keeps_other_statuses(): void
    {
        $onlyCancelled = $this->customer('Ana Cancelada');
        $mixed = $this->customer('Bruno Mixto');
        $failed = $this->customer('Carla Fallida');

        $this->order($onlyCancelled, '2026-11-10', OrderStatus::CANCELLED);
        $this->order($mixed, '2026-11-10', OrderStatus::CANCELLED);
        $this->order($mixed, '2026-12-10', OrderStatus::IN_PROCESS);
        $this->order($failed, '2026-11-10', OrderStatus::FAILED);

        $data = $this->participants()->assertOk()->json('data');

        $this->assertSame([$mixed, $failed], array_column($data, 'id'));
        $this->assertSame(1, $data[0]['orders_count'], 'el pedido cancelado no cuenta');
    }

    public function test_no_duplicates_excludes_soft_deleted_and_returns_contract_fields(): void
    {
        $barrio = (int) DB::table('neighborhoods')->insertGetId(['name' => 'Alberdi', 'deleted_at' => now()]);
        $juan = $this->customer('Juan Pérez', ['cellphone' => '0351 15-555-1234', 'address' => 'San Martín 100', 'id_neighborhood' => $barrio]);
        $deleted = $this->customer('Borrado Cliente', ['deleted_at' => now()]);

        $this->order($juan, '2026-11-01');
        $this->order($juan, '2026-11-20');
        $this->order($juan, '2026-12-05');
        $this->order($juan, '2026-10-05');
        $this->order($deleted, '2026-11-05');
        $sinBarrio = $this->customer('Kiosco', ['cellphone' => '000']);
        $this->order($sinBarrio, '2026-10-05');

        $res = $this->participants()->assertOk();

        $res->assertExactJson([
            'data' => [[
                'id' => $juan,
                'name' => 'Juan Pérez',
                'display_name' => 'Juan P.',
                'first_name' => 'Juan',
                'phone' => '0351 15-555-1234',
                'whatsapp_phone' => '5493515551234',
                'address' => 'San Martín 100',
                'zone' => 'Alberdi',
                'orders_count' => 3,
            ]],
            'total' => 1,
        ]);
    }

    public function test_customer_without_neighborhood_or_valid_cellphone_gets_nulls(): void
    {
        $this->order($this->customer('Kiosco', ['cellphone' => '000', 'id_neighborhood' => 999]), '2026-11-05');

        $row = $this->participants()->json('data.0');

        $this->assertSame('Kiosco', $row['first_name']);
        $this->assertNull($row['zone']);
        $this->assertNull($row['whatsapp_phone']);
        $this->assertSame('000', $row['phone']);
    }

    /**
     * @dataProvider argentinePhones
     */
    public function test_normalizes_argentine_mobile_for_whatsapp(?string $raw, ?string $expected): void
    {
        $this->assertSame($expected, Customer::normalizeArgentineMobile($raw));
    }

    public function argentinePhones(): array
    {
        return [
            'córdoba con 0 y 15' => ['0351 15-555-1234', '5493515551234'],
            'córdoba sin 0 ni 15' => ['351 5551234', '5493515551234'],
            'córdoba con 15 sin 0' => ['351 15 5551234', '5493515551234'],
            'caba con 011 15' => ['(011) 15-2345-6789', '5491123456789'],
            'caba sin prefijos' => ['11 2345 6789', '5491123456789'],
            'internacional con +54 9' => ['+54 9 11 2345-6789', '5491123456789'],
            'internacional sin 9' => ['+54 11 2345-6789', '5491123456789'],
            'internacional 0054 9' => ['0054 9 351 555 1234', '5493515551234'],
            'ya normalizado' => ['5493515551234', '5493515551234'],
            'característica de 4 con 15' => ['02966 15 123456', '5492966123456'],
            'solo 15 sin característica' => ['15 5555-1234', null],
            'local sin característica' => ['4555-1234', null],
            'placeholder' => ['000', null],
            'vacío' => ['', null],
            'null' => [null, null],
            'demasiados dígitos' => ['351 555 1234 / 351 666 7890', null],
        ];
    }

    public function test_orders_alphabetically_by_name(): void
    {
        foreach (['Zoe Paz', 'Ana Ríos', 'Mario Bros'] as $name) {
            $this->order($this->customer($name), '2026-12-01');
        }

        $names = array_column($this->participants()->json('data'), 'name');

        $this->assertSame(['Ana Ríos', 'Mario Bros', 'Zoe Paz'], $names);
    }

    public function test_display_name(): void
    {
        $cases = [
            'Juan Pérez' => 'Juan P.',
            '  María   Laura  García ' => 'María G.',
            'Kiosco' => 'Kiosco',
            'juan émbolo' => 'juan É.',
        ];
        foreach ($cases as $name => $expected) {
            $this->assertSame($expected, (new Customer(['name' => $name]))->display_name);
        }
    }

    public function test_run_draws_requested_number_of_distinct_winners(): void
    {
        $ids = [];
        for ($i = 1; $i <= 6; $i++) {
            $ids[] = $id = $this->customer("Cliente Nro{$i}");
            $this->order($id, '2026-12-0' . $i);
        }
        $this->order($this->customer('Fuera Rango'), '2026-09-01');

        foreach ([1, 3, 6] as $count) {
            $res = $this->postJson('/api/v1/raffles/run', ['year' => 2026, 'months' => [11, 12], 'winners' => $count])
                ->assertOk()
                ->assertJsonStructure([
                    'participants_total',
                    'winners' => [['id', 'name', 'display_name', 'first_name', 'phone', 'whatsapp_phone', 'address', 'zone', 'orders_count']],
                    'drawn_at',
                ]);

            $winnerIds = array_column($res->json('winners'), 'id');
            $this->assertSame(6, $res->json('participants_total'));
            $this->assertCount($count, $winnerIds);
            $this->assertCount($count, array_unique($winnerIds));
            $this->assertEmpty(array_diff($winnerIds, $ids));
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}-03:00$/', $res->json('drawn_at'));
        }
    }

    public function test_run_does_not_write_to_the_database(): void
    {
        $this->order($this->customer('Ana Gómez'), '2026-11-15');
        DB::enableQueryLog();

        $this->postJson('/api/v1/raffles/run', ['year' => 2026, 'months' => [11], 'winners' => 1])->assertOk();

        foreach (DB::getQueryLog() as $q) {
            $this->assertMatchesRegularExpression('/^\s*select/i', $q['query']);
        }
    }

    public function test_run_rejects_more_winners_than_participants(): void
    {
        $this->order($this->customer('Ana Gómez'), '2026-11-15');
        $this->order($this->customer('Bruno Díaz'), '2026-11-16');

        $this->postJson('/api/v1/raffles/run', ['year' => 2026, 'months' => [11], 'winners' => 3])
            ->assertStatus(422)
            ->assertJsonValidationErrors('winners')
            ->assertJsonFragment(['winners' => ['Hay 2 participante(s): no se pueden sortear 3 ganadores.']]);
    }

    public function test_run_rejects_when_there_are_no_participants(): void
    {
        $this->order($this->customer('Ana Gómez'), '2026-11-15', OrderStatus::CANCELLED);

        $this->postJson('/api/v1/raffles/run', ['year' => 2026, 'months' => [11], 'winners' => 1])
            ->assertStatus(422)
            ->assertJsonFragment(['winners' => ['No hay participantes para los meses elegidos.']]);
    }

    /**
     * @dataProvider invalidPeriods
     */
    public function test_rejects_invalid_period(array $payload, string $field): void
    {
        $this->order($this->customer('Ana Gómez'), '2026-11-15');

        $this->participants($payload)->assertStatus(422)->assertJsonValidationErrors($field);
        $this->postJson('/api/v1/raffles/run', $payload + ['winners' => 1])
            ->assertStatus(422)->assertJsonValidationErrors($field);
    }

    public function invalidPeriods(): array
    {
        $nextYear = (int) date('Y') + 1;

        return [
            'sin año' => [['months' => [11]], 'year'],
            'año anterior a 2015' => [['year' => 2014, 'months' => [11]], 'year'],
            'año muy futuro' => [['year' => $nextYear + 1, 'months' => [11]], 'year'],
            'año no entero' => [['year' => 'dos mil', 'months' => [11]], 'year'],
            'sin meses' => [['year' => 2026], 'months'],
            'meses vacío' => [['year' => 2026, 'months' => []], 'months'],
            'meses no array' => [['year' => 2026, 'months' => 11], 'months'],
            'mes 0' => [['year' => 2026, 'months' => [0]], 'months.0'],
            'mes 13' => [['year' => 2026, 'months' => [13]], 'months.0'],
            'mes no entero' => [['year' => 2026, 'months' => ['nov']], 'months.0'],
            'meses repetidos' => [['year' => 2026, 'months' => [11, 11]], 'months.0'],
        ];
    }

    /**
     * @dataProvider invalidWinners
     */
    public function test_run_rejects_invalid_winners($winners): void
    {
        $this->order($this->customer('Ana Gómez'), '2026-11-15');

        $payload = ['year' => 2026, 'months' => [11]];
        if ($winners !== null) {
            $payload['winners'] = $winners;
        }

        $this->postJson('/api/v1/raffles/run', $payload)
            ->assertStatus(422)->assertJsonValidationErrors('winners');
    }

    public function invalidWinners(): array
    {
        return [
            'falta' => [null],
            'cero' => [0],
            'negativo' => [-1],
            'no entero' => [1.5],
            'texto' => ['uno'],
        ];
    }
}
