# Sorteos (módulo v1)

Sorteo entre clientes que compraron en ciertos meses: listado de participantes y elección de ganadores en el servidor. No guarda nada en la base (decisión del dueño para la v1).

Última revisión: 2026-12-30 (basado en el código actual).

## Archivos

| Archivo | Qué hace |
|---|---|
| `app/Models/Customer.php` | Scope `withOrdersInMonths`, `raffleParticipants()`, `drawRaffleWinners()`, accessors `display_name`, `first_name`, `whatsapp_phone`, `normalizeArgentineMobile()`, `toRaffleParticipant()` |
| `app/Http/Controllers/Api/V1/RafflesController.php` | Validación y respuesta de los dos endpoints |
| `routes/api.php` | Rutas, dentro de `auth:api` como el resto de la API admin |
| `tests/Feature/RafflesApiTest.php` | Filtro por meses/año, cancelados, duplicados, soft-deleted, ganadores distintos, 422, normalización de celular |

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
{
  "id": 12,
  "name": "Juan Pérez",
  "display_name": "Juan P.",
  "first_name": "Juan",
  "phone": "0351 15-555-1234",
  "whatsapp_phone": "5493515551234",
  "address": "San Martín 100",
  "zone": "Alberdi",
  "orders_count": 3
}
```

- `display_name`: primera palabra de `name` + inicial (mayúscula) de la **última** palabra + punto. `"María Laura García"` → `"María G."`; un nombre de una sola palabra queda igual.
- `first_name`: primera palabra de `name` (para el mensaje al ganador).
- `phone`: `customers.cellphone`, o `telephone` si el celular está vacío.
- `zone`: **barrio** del cliente, `neighborhoods.name` vía `customers.id_neighborhood` (el mismo que sale en la factura, `resources/views/templates/factura.blade.php`). Se muestra aunque el barrio esté soft-deleted, como en la factura. `null` si el cliente no tiene barrio. Ojo: no es `zones.name` (la zona de reparto), aunque la key se llame `zone`.
- `whatsapp_phone`: ver abajo.
- `drawn_at`: ISO 8601 en hora de Argentina (`America/Argentina/Buenos_Aires`), ej. `2026-12-30T15:00:00-03:00`.

## Validaciones (422)

| Campo | Regla |
|---|---|
| `year` | Requerido, entero, entre 2015 y el año actual (Argentina) + 1 |
| `months` | Requerido, array no vacío; cada mes entero 1..12, sin repetidos |
| `winners` (solo `run`) | Requerido, entero ≥ 1 |
| `winners` vs participantes | Sin participantes: `"No hay participantes para los meses elegidos."`. Más ganadores que participantes: `"Hay N participante(s): no se pueden sortear M ganadores."` |

## WhatsApp (`whatsapp_phone`)

`customers` no tiene campo ni flag de WhatsApp: se usa `customers.cellphone` (no `telephone`) y se asume que ese celular tiene WhatsApp. `Customer::normalizeArgentineMobile()` lo lleva al formato de `wa.me`: `549` + característica + número (10 dígitos nacionales), solo dígitos.

| Paso | Regla |
|---|---|
| 1 | Se quedan solo los dígitos |
| 2 | Se saca `00` inicial y, si quedan 12+ dígitos, `54` (y el `9` de celular que le sigue) |
| 3 | Se saca el `0` de larga distancia |
| 4 | Si quedan 12 dígitos, se saca el `15` que sigue a la característica (de 2, 3 o 4 dígitos) |
| 5 | Tiene que quedar en 10 dígitos, sin empezar con 0, y si empieza con 1 que sea 11. Si no, `null` |

| Entrada | Salida |
|---|---|
| `0351 15-555-1234` | `5493515551234` |
| `(011) 15-2345-6789` | `5491123456789` |
| `+54 9 11 2345-6789` | `5491123456789` |
| `02966 15 123456` | `5492966123456` |
| `15 5555-1234` (sin característica) | `null` |
| `000`, vacío | `null` |

Límite: con solo los dígitos no se puede distinguir un fijo de un celular de 10 dígitos; si en `cellphone` cargaron un fijo con característica, sale como si fuera celular.

## Sorteo

`Customer::drawRaffleWinners()` hace un Fisher-Yates parcial con `random_int` (CSPRNG) sobre la lista de participantes: `winners` ganadores distintos, cada uno con la misma probabilidad. Los ganadores salen en el orden en que fueron sorteados.

## Riesgos y pendientes

- No hay registro del sorteo: si se repite el `POST`, salen otros ganadores y no queda constancia de cuál fue el "oficial". ⚠️ A confirmar si hace falta persistirlo en una v2.
- Sin permisos por rol: cualquier usuario logueado de la API admin puede listar y sortear (mismo criterio que el resto de la API sin policy).
