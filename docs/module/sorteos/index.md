# Sorteos (módulo v1)

Sorteo entre clientes que compraron en ciertos meses: listado de participantes y elección de ganadores en el servidor. No guarda nada en la base (decisión del dueño para la v1).

Última revisión: 2026-12-30 (basado en el código actual).

## Archivos

| Archivo | Qué hace |
|---|---|
| `app/Models/Customer.php` | Scope `withOrdersInMonths`, `raffleParticipants()`, `drawRaffleWinners()`, accessor `display_name`, `toRaffleParticipant()` |
| `app/Http/Controllers/Api/V1/RafflesController.php` | Validación y respuesta de los dos endpoints |
| `routes/api.php` | Rutas, dentro de `auth:api` como el resto de la API admin |
| `tests/Feature/RafflesApiTest.php` | Filtro por meses/año, cancelados, duplicados, soft-deleted, ganadores distintos, 422 |

Sin tablas ni migraciones nuevas.

## Quién participa

Un cliente participa si tiene **al menos un pedido no cancelado cuya fecha cae en alguno de los meses elegidos del año**.

| Regla | Detalle |
|---|---|
| Fecha del pedido | `orders.date` (la misma que usa Inicio para "ventas del mes", `app/Services/HomeDashboardService.php`). No `created_at` |
| Cancelado | `orders.status = 'cancelled'` (`OrderStatus::CANCELLED`). Esos pedidos no cuentan. `status` NULL cuenta como válido, igual que `HomeDashboardService::validOrders()` |
| Otros estados | Cuentan todos los demás, incluido `failed` (el dashboard de finanzas sí excluye `failed` de las ventas; acá solo se excluye cancelado) |
| Clientes borrados | Los soft-deleted (`customers.deleted_at`) no participan |
| Duplicados | Un cliente aparece una sola vez; `orders_count` = cantidad de pedidos que califican |
| Orden | Alfabético por `customers.name` (collation de la base), desempate por `id` |

El filtro arma un rango `[día 1, día 1 del mes siguiente)` por mes elegido sobre `orders.date` (índice-friendly, sin `MONTH()`).

Ejemplo, meses `[11, 12]` de 2026: un pedido del 2026-11-01 entra, uno del 2026-12-31 entra, uno del 2026-10-31 o del 2027-01-01 no; un cliente con un pedido cancelado en noviembre y uno en proceso en diciembre entra con `orders_count = 1`.

## Endpoints

| Método | Ruta | Body / query | Respuesta |
|---|---|---|---|
| GET | `/api/v1/raffles/participants` | `year`, `months[]` | `{ data: [participante], total }` |
| POST | `/api/v1/raffles/run` | `{ year, months, winners }` | `{ participants_total, winners: [participante], drawn_at }` |

Participante:

```json
{ "id": 12, "name": "Juan Pérez", "display_name": "Juan P.", "phone": "...", "address": "...", "orders_count": 3 }
```

- `display_name`: primera palabra de `name` + inicial (mayúscula) de la **última** palabra + punto. `"María Laura García"` → `"María G."`; un nombre de una sola palabra queda igual.
- `phone`: `customers.cellphone`, o `telephone` si el celular está vacío.
- `drawn_at`: ISO 8601 en hora de Argentina (`America/Argentina/Buenos_Aires`), ej. `2026-12-30T15:00:00-03:00`.

## Validaciones (422)

| Campo | Regla |
|---|---|
| `year` | Requerido, entero, entre 2015 y el año actual (Argentina) + 1 |
| `months` | Requerido, array no vacío; cada mes entero 1..12, sin repetidos |
| `winners` (solo `run`) | Requerido, entero ≥ 1 |
| `winners` vs participantes | Sin participantes: `"No hay participantes para los meses elegidos."`. Más ganadores que participantes: `"Hay N participante(s): no se pueden sortear M ganadores."` |

## Sorteo

`Customer::drawRaffleWinners()` hace un Fisher-Yates parcial con `random_int` (CSPRNG) sobre la lista de participantes: `winners` ganadores distintos, cada uno con la misma probabilidad. Los ganadores salen en el orden en que fueron sorteados.

## Riesgos y pendientes

- No hay registro del sorteo: si se repite el `POST`, salen otros ganadores y no queda constancia de cuál fue el "oficial". ⚠️ A confirmar si hace falta persistirlo en una v2.
- Sin permisos por rol: cualquier usuario logueado de la API admin puede listar y sortear (mismo criterio que el resto de la API sin policy).
