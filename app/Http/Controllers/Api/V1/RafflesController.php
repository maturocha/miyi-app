<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Sorteos v1 (docs/module/sorteos/index.md): participantes por meses de pedido
 * y sorteo en el servidor. No se guarda nada en la base.
 */
class RafflesController extends Controller
{
    const TZ = 'America/Argentina/Buenos_Aires';

    /**
     * GET /raffles/participants?year=2026&months[]=11&months[]=12
     */
    public function participants(Request $request): JsonResponse
    {
        $data = $request->validate($this->periodRules());

        $participants = Customer::raffleParticipants((int) $data['year'], $this->months($data));

        return response()->json([
            'data' => $participants->map(function (Customer $c) {
                return $c->toRaffleParticipant();
            })->values(),
            'total' => $participants->count(),
        ]);
    }

    /**
     * POST /raffles/run { year, months, winners }
     */
    public function run(Request $request): JsonResponse
    {
        $data = $request->validate($this->periodRules() + [
            'winners' => 'required|integer|min:1',
        ]);

        $participants = Customer::raffleParticipants((int) $data['year'], $this->months($data));
        $total = $participants->count();
        $winners = (int) $data['winners'];

        if ($total === 0) {
            throw ValidationException::withMessages([
                'winners' => 'No hay participantes para los meses elegidos.',
            ]);
        }
        if ($winners > $total) {
            throw ValidationException::withMessages([
                'winners' => "Hay {$total} participante(s): no se pueden sortear {$winners} ganadores.",
            ]);
        }

        return response()->json([
            'participants_total' => $total,
            'winners' => Customer::drawRaffleWinners($participants, $winners)->map(function (Customer $c) {
                return $c->toRaffleParticipant();
            })->values(),
            'drawn_at' => Carbon::now(self::TZ)->toIso8601String(),
        ]);
    }

    private function periodRules(): array
    {
        return [
            'year' => 'required|integer|between:2015,' . (Carbon::now(self::TZ)->year + 1),
            'months' => 'required|array|min:1',
            'months.*' => 'required|integer|between:1,12|distinct',
        ];
    }

    /**
     * @return int[]
     */
    private function months(array $data): array
    {
        return array_map('intval', $data['months']);
    }
}
