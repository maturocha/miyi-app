<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * PUT /api/v1/orders/{id}: el campo `date` es YYYY-MM-DD. Un ISO con hora
 * (que el front no manda) se rechaza en vez de corrimiento de día al guardar,
 * y un update sin `date` conserva la fecha guardada.
 */
class OrderUpdateDateTest extends TestCase
{
    use BuildsLedgerSchema;

    /** @var int */
    private $adminId;

    /** @var int */
    private $orderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildDeliverySchema();
        $this->buildOrderLinesSchema();

        // El update escribe `notes`, que el schema compartido no incluye.
        if (! Schema::hasColumn('orders', 'notes')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('notes', 1000)->nullable();
            });
        }

        $this->adminId = $this->createUser(1);

        $zoneId = DB::table('zones')->insertGetId(['name' => 'Zona Norte']);
        $neighborhoodId = DB::table('neighborhoods')->insertGetId(['name' => 'Centro', 'id_zone' => $zoneId]);
        $customerId = DB::table('customers')->insertGetId([
            'name' => 'Almacén Don Pepe',
            'address' => 'San Martín 123',
            'cellphone' => '3511234567',
            'type' => 'minorista',
            'id_neighborhood' => $neighborhoodId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->orderId = DB::table('orders')->insertGetId([
            'id_customer' => $customerId,
            'id_user' => $this->adminId,
            'date' => '2026-12-09',
            'total' => 0,
            'created_at' => '2026-12-09 22:00:00',
            'updated_at' => '2026-12-09 22:00:00',
        ]);

        $this->actingAs(User::findOrFail($this->adminId), 'api');
    }

    private function storedDate(): string
    {
        return (string) DB::table('orders')->where('id', $this->orderId)->value('date');
    }

    public function test_update_with_ymd_date_stores_that_date(): void
    {
        $this->putJson('/api/v1/orders/'.$this->orderId, ['date' => '2026-12-10'])
            ->assertOk();

        $this->assertSame('2026-12-10', $this->storedDate());
    }

    public function test_update_without_date_keeps_existing_date(): void
    {
        $this->putJson('/api/v1/orders/'.$this->orderId, ['notes' => 'sin fecha'])
            ->assertOk();

        $this->assertSame('2026-12-09', $this->storedDate());
    }

    public function test_update_with_null_date_keeps_existing_date(): void
    {
        $this->putJson('/api/v1/orders/'.$this->orderId, ['date' => null, 'notes' => 'fecha null'])
            ->assertOk();

        $this->assertSame('2026-12-09', $this->storedDate());
    }

    public function test_update_with_iso_datetime_is_rejected(): void
    {
        $this->putJson('/api/v1/orders/'.$this->orderId, ['date' => '2026-12-09T23:30:00.000Z'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date']);

        $this->assertSame('2026-12-09', $this->storedDate());
    }
}
