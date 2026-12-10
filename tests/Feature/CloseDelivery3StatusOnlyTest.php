<?php

namespace Tests\Feature;

use App\Models\Delivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\BuildsLedgerSchema;
use Tests\TestCase;

/**
 * Migración 2026_12_09_100000_close_delivery_3_status_only: cierra solo el
 * reparto 3 (finished -> closed) sin efectos de ledger, saldos ni pedidos.
 *
 * Qué prueba: que la migración cambia solo deliveries.status, que no crea
 * asientos ni cambia saldos, que es idempotente, que su guarda la hace no
 * hacer nada (sin excepción) en cada caso que no coincide, y que down() revierte.
 *
 * Control: un Delivery::update() con el mismo fixture SÍ crea asientos (el
 * observer está activo). Así el "cero asientos" de la migración es significativo.
 *
 * Lo que SQLite no prueba: lockForUpdate (SQLite lo ignora), la ejecución contra
 * MariaDB/MySQL de producción, y los triggers de stock de producción.
 */
class CloseDelivery3StatusOnlyTest extends TestCase
{
    use BuildsLedgerSchema;

    private const MIGRATION_FILE = '2026_12_09_100000_close_delivery_3_status_only.php';

    /** @var int */
    private $repartidor;

    /** @var int */
    private $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLedgerSchema();
        $this->buildDeliverySchema();
        $this->buildOrderLinesSchema();
        $this->buildOrderCostSchema();

        require_once database_path('migrations/' . self::MIGRATION_FILE);

        $this->repartidor = $this->createUser(2);
        $this->cliente = $this->createCustomer('Cliente Reparto 3');
        DB::table('customers')->where('id', $this->cliente)->update(['current_balance' => 500]);
    }

    /**
     * Reparto 3 con dos pedidos entregados por defecto. Los overrides permiten
     * armar los casos de la guarda.
     */
    private function seedDelivery3(array $overrides = [], array $deliveryOrderStatuses = ['delivered', 'delivered']): void
    {
        DB::table('deliveries')->insert(array_merge([
            'id' => 3,
            'delivery_date' => '2026-02-23',
            'status' => 'finished',
            'owner_user_id' => $this->repartidor,
            'started_at' => '2026-02-23 07:13:00',
            'finished_at' => '2026-02-23 15:15:00',
            'expenses_amount' => 0,
            'notes' => 'nota original',
            'created_at' => '2026-02-23 07:00:00',
            'updated_at' => '2026-02-23 15:15:00',
        ], $overrides));

        foreach ($deliveryOrderStatuses as $i => $deliveryStatus) {
            $orderId = (int) DB::table('orders')->insertGetId([
                'id_customer' => $this->cliente,
                'id_user' => $this->repartidor,
                'date' => '2026-02-23',
                'status' => 'delivered',
                'total' => 1000 * ($i + 1),
                'discount' => 0,
                'delivery_cost' => 0,
                'total_bruto' => 1000 * ($i + 1),
                'created_at' => '2026-02-23 08:00:00',
                'updated_at' => '2026-02-23 08:00:00',
            ]);

            DB::table('delivery_orders')->insert([
                'delivery_id' => 3,
                'order_id' => $orderId,
                'sequence' => $i + 1,
                'delivery_status' => $deliveryStatus,
                'collected_amount' => $deliveryStatus === 'delivered' ? 1000 : 0,
                'created_at' => '2026-02-23 08:00:00',
                'updated_at' => '2026-02-23 08:00:00',
            ]);
        }
    }

    /**
     * Ejecuta up() o down() sin ensuciar la salida de PHPUnit (la migración
     * imprime un mensaje cuando omite el cierre).
     */
    private function runCloseMigration(string $method = 'up'): void
    {
        ob_start();
        try {
            (new \CloseDelivery3StatusOnly())->{$method}();
        } finally {
            ob_end_clean();
        }
    }

    /** Reemplaza el logger por uno que guarda los warnings (sin Mockery). */
    private function fakeLog(): object
    {
        $log = new class {
            public $warnings = [];

            public function warning($message, array $context = [])
            {
                $this->warnings[] = $message;
            }
        };
        Log::swap($log);

        return $log;
    }

    private function deliveryRow(): object
    {
        return DB::table('deliveries')->where('id', 3)->first();
    }

    /** Snapshot de todas las tablas que el cierre por app tocaría. */
    private function ledgerSnapshot(): array
    {
        return [
            'deliveries' => DB::table('deliveries')->orderBy('id')->get()->map(function ($r) {
                return (array) $r;
            })->all(),
            'delivery_orders' => DB::table('delivery_orders')->orderBy('id')->get()->map(function ($r) {
                return (array) $r;
            })->all(),
            'orders' => DB::table('orders')->orderBy('id')->get()->map(function ($r) {
                return (array) $r;
            })->all(),
            'customers' => DB::table('customers')->orderBy('id')->get()->map(function ($r) {
                return (array) $r;
            })->all(),
            'account_entries' => DB::table('account_entries')->count(),
            'account_entry_payment_methods' => DB::table('account_entry_payment_methods')->count(),
        ];
    }

    public function test_cierra_el_reparto_3_cambiando_solo_el_status(): void
    {
        $this->seedDelivery3();
        $antes = (array) $this->deliveryRow();

        $this->runCloseMigration();

        $despues = (array) $this->deliveryRow();
        $this->assertSame('closed', $despues['status']);

        unset($antes['status']);
        unset($despues['status']);
        $this->assertSame($antes, $despues, 'Solo deliveries.status puede cambiar (updated_at y finished_at incluidos).');
    }

    public function test_no_crea_asientos_ni_cambia_saldos_pedidos_ni_pivots(): void
    {
        $this->seedDelivery3();
        $antes = $this->ledgerSnapshot();

        $this->runCloseMigration();

        $despues = $this->ledgerSnapshot();
        $this->assertSame(0, $despues['account_entries']);
        $this->assertSame(0, $despues['account_entry_payment_methods']);
        $this->assertSame(0, (int) DB::table('account_entries')->count());
        $this->assertEquals(500, (float) DB::table('customers')->where('id', $this->cliente)->value('current_balance'));

        // deliveries queda fuera: su único cambio esperado es status (ver test anterior).
        unset($antes['deliveries'], $despues['deliveries']);
        $this->assertSame($antes, $despues, 'Ningún otro dato del cierre puede cambiar.');
    }

    public function test_control_el_update_de_eloquent_si_crea_asientos_y_mueve_saldo(): void
    {
        // Mismo fixture, pero por el camino de la app: prueba que el observer está activo
        // y que el "cero asientos" de la migración viene de usar DB::table, no de un fixture vacío.
        $this->seedDelivery3();

        Delivery::find(3)->update(['status' => 'closed']);

        $this->assertGreaterThan(0, DB::table('account_entries')->count());
        $this->assertNotEquals(500, (float) DB::table('customers')->where('id', $this->cliente)->value('current_balance'));
    }

    public function test_es_idempotente_con_dos_corridas(): void
    {
        $this->seedDelivery3();
        $this->runCloseMigration();
        $trasPrimera = $this->ledgerSnapshot();

        $this->runCloseMigration();

        $this->assertSame('closed', $this->deliveryRow()->status);
        $this->assertSame($trasPrimera, $this->ledgerSnapshot());
    }

    public function test_no_hace_nada_si_el_status_es_in_progress(): void
    {
        $this->seedDelivery3(['status' => 'in_progress', 'finished_at' => null]);
        $log = $this->fakeLog();

        $this->runCloseMigration();

        $this->assertCount(1, $log->warnings);

        $this->assertSame('in_progress', $this->deliveryRow()->status);
    }

    public function test_no_hace_nada_si_la_fecha_no_es_2026_02_23(): void
    {
        $this->seedDelivery3(['delivery_date' => '2026-02-20']);
        $log = $this->fakeLog();

        $this->runCloseMigration();

        $this->assertCount(1, $log->warnings);

        $this->assertSame('finished', $this->deliveryRow()->status);
    }

    public function test_no_hace_nada_si_algun_pedido_no_fue_entregado(): void
    {
        $this->seedDelivery3([], ['delivered', 'untouched']);
        $log = $this->fakeLog();

        $this->runCloseMigration();

        $this->assertCount(1, $log->warnings);

        $this->assertSame('finished', $this->deliveryRow()->status);
    }

    public function test_no_hace_nada_si_el_reparto_no_tiene_pedidos(): void
    {
        $this->seedDelivery3([], []);
        $log = $this->fakeLog();

        $this->runCloseMigration();

        $this->assertCount(1, $log->warnings);

        $this->assertSame('finished', $this->deliveryRow()->status);
    }

    public function test_no_hace_nada_y_no_lanza_si_el_reparto_3_no_existe(): void
    {
        $log = $this->fakeLog();

        $this->runCloseMigration();

        $this->assertCount(1, $log->warnings);

        $this->assertSame(0, DB::table('deliveries')->count());
    }

    public function test_down_revierte_a_finished_si_esta_closed(): void
    {
        $this->seedDelivery3();
        $this->runCloseMigration();
        $this->assertSame('closed', $this->deliveryRow()->status);

        $this->runCloseMigration('down');

        $this->assertSame('finished', $this->deliveryRow()->status);
    }

    public function test_down_no_toca_un_reparto_que_no_esta_closed(): void
    {
        $this->seedDelivery3(['status' => 'in_progress', 'finished_at' => null]);

        $this->runCloseMigration('down');

        $this->assertSame('in_progress', $this->deliveryRow()->status);
    }
}
