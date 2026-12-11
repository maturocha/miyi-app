# Gastos (módulo v1)

Gastos de la operación: los de un reparto (`delivery_id`) y los generales (sin reparto). Reemplaza a `deliveries.expenses_amount` como fuente del neto y del dashboard de finanzas. El control de caja (fase 2) no está incluido.

Última revisión: 2026-12-11 (basado en el código actual).

## Modelo

Tabla `expenses` (`database/migrations/2026_12_11_100000_create_expenses_table.php`), modelo `App\Models\Expense`.

| Columna | Tipo | Notas |
|---|---|---|
| `id` | bigint | |
| `date` | date | Fecha del gasto. Para gastos de reparto, la del reparto al migrar |
| `amount` | decimal(12,2) | > 0 (validado en la API) |
| `category` | string(50) | Key de `App\Models\Enums\ExpenseCategory` |
| `payment_method` | string(50) | Reusa `App\Models\Enums\PaymentMethod`: `cash`, `transfer`, `card`, `mercado_pago`, `other` |
| `notes` | text, nullable | |
| `delivery_id` | bigint, nullable | FK a `deliveries.id`, `ON DELETE CASCADE` |
| `user_id` | int, nullable | FK a `users.id`, `ON DELETE SET NULL`. Quien cargó el gasto |
| `created_at`, `updated_at` | timestamps | |

Relaciones: `Delivery::expenses()` (hasMany), `Expense::delivery()` y `Expense::user()` (belongsTo).

## Categorías

La columna `expenses.category` es `string(50)`, **no** un enum de MySQL. Las keys válidas son las constantes de `App\Models\Enums\ExpenseCategory` (mismo criterio que `PaymentMethod`). Ese mismo listado alimenta `GET /expense-categories` y la validación (`Rule::in`). Sumar una categoría = agregar la constante, su label en `labels()`, y actualizar esta tabla. No hace falta migración.

El orden de la tabla es el de `GET /expense-categories`. Pagos a proveedores no es una categoría: va en un módulo aparte.

| key | Label |
|---|---|
| `fuel` | Combustible |
| `tolls` | Peajes y cochera |
| `travel` | Viáticos |
| `vehicle_maintenance` | Mantenimiento de vehículos |
| `utilities` | Servicios (luz, internet, teléfono, agua) |
| `staff` | Personal (sueldos y changas) |
| `accounting` | Contador y honorarios |
| `software` | Sistemas y software |
| `taxes` | Impuestos (monotributo, IIBB, patentes) |
| `bank_fees` | Comisiones bancarias y Mercado Pago |
| `insurance` | Seguros |
| `supplies` | Insumos y embalaje |
| `other` | Otros |

Las keys `rent`, `maintenance` y `salaries` ya no existen: la API responde 422 si llegan. Todavía no corrió ninguna migración de gastos en producción, así que no hay filas con esas keys.

## Endpoints

| Método | Ruta | Qué hace |
|---|---|---|
| GET | `/expense-categories` | `{ data: [{ key, label }] }` |
| GET | `/expenses` | Listado paginado. Filtros: `from`, `to` (Y-m-d, sobre `date`), `category`, `payment_method`, `delivery_id`, `scope` = `all` \| `general` \| `delivery`, `per_page` (máx. 100) |
| POST | `/expenses` | Crea. Body: `date` (Y-m-d), `amount` (> 0), `category`, `payment_method`, `notes?`, `delivery_id?`. 201 |
| PUT | `/expenses/{id}` | Edita; todos los campos opcionales. `delivery_id: null` lo pasa a general |
| DELETE | `/expenses/{id}` | Borra (hard delete). 204 |
| GET | `/deliveries/{id}` | Suma `expenses` (lista), `expenses_total`, y `totals.expenses` / `totals.net` desde la tabla |
| PUT | `/deliveries/{id}/expenses` | **Retirado: 410** |
| GET | `/finance/expenses` | Totales del rango por scope, categoría, mes y medio de pago (ver abajo) |

Un reparto puede tener N gastos (`hasMany`): `GET /deliveries/{id}` devuelve todos en `expenses`, y `expenses_total` es su suma.

### Totales: `GET /finance/expenses`

Método `FinanceDashboardController::expenses`, dentro de la sección de finanzas (`finance/dashboard`).

Query: `date_from` y `date_to` (Y-m-d, obligatorios, `date_to >= date_from`, máximo 366 días inclusive; si no, 422), `delivery_id` (opcional), `scope` = `all` \| `general` \| `delivery` (opcional, default `all`). Filtra por `expenses.date`. Permisos: los de `finance/dashboard` (roles 1, 2, 4), que son los mismos de `GET /expenses`. Una query agrupada por dimensión, sin N+1.

Parámetros de error: sin `date_from`/`date_to` o con `date_to < date_from` → 422 con el error de validación de Laravel; rango de más de 366 días → 422 `{ "message": "date range cannot exceed 366 days" }`.

```json
{
  "meta": { "date_from": "2026-03-01", "date_to": "2026-04-30" },
  "total": 239.75,
  "by_category": [
    { "key": "utilities", "label": "Servicios (luz, internet, teléfono, agua)", "total": 100.0, "count": 1 },
    { "key": "fuel", "label": "Combustible", "total": 85.5, "count": 2 }
  ],
  "by_month": [
    { "month": "2026-03", "total": 199.75 },
    { "month": "2026-04", "total": 40.0 }
  ],
  "by_payment_method": [
    { "key": "cash", "total": 125.5 },
    { "key": "transfer", "total": 100.0 }
  ],
  "by_scope": { "general": 125.5, "delivery": 114.25 }
}
```

- Sin `data` envoltorio (igual que `finance/dashboard` y `reports/profitability`).
- `by_category`, `by_payment_method`: solo las keys con gastos en el rango, de mayor a menor `total`. `by_month`: solo meses con gastos, ascendente (`YYYY-MM`). `by_scope` siempre trae `general` y `delivery`.
- `total` = `by_scope.general + by_scope.delivery` = suma de `by_category` = suma de `by_month` = suma de `by_payment_method`.
- Los parámetros de rango son los mismos que `finance/dashboard` (`date_from`/`date_to`). El `GET /analytics/expenses` anterior fue retirado (404).

Lógica: los resúmenes son métodos estáticos de `App\Models\Expense` (`summary`, `totalsByScope`, `totalsByCategory`, `totalsByMonth`, `totalsByPaymentMethod`, `totalAmount`), construidos sobre `Expense::filtered($filters)`, que aplica los scopes `betweenDates`, `scopedTo`, `ofDelivery` y `ofOwner`.

Respuesta de un gasto (`ExpenseResource`): `id`, `date`, `amount`, `category`, `category_label`, `payment_method`, `notes`, `delivery_id`, `delivery` (`{ id, date }` o `null`), `user` (`{ id, name }` o `null`), `created_at`.

El listado devuelve `meta` con `current_page`, `last_page`, `per_page`, `total` y **`total_amount`**: la suma del filtro completo, no de la página.

## Permisos

Roles según `docs/module/repartos/permisos.md` (1 admin, 2 ventas, 3 repartidor, 4 administración).

| Acción | Gasto de reparto, reparto **no cerrado** | Gasto de reparto, reparto **cerrado** | Gasto general (sin reparto) |
|---|---|---|---|
| Listar (`GET /expenses`) | 1, 2, 4 | 1, 2, 4 | 1, 2, 4 |
| Crear / editar / borrar | Encargado si `in_progress`, o 1, 3, 4 | **Solo 1 (admin)** | 1, 4 |

Política: `App\Policies\ExpensePolicy`. Regla de cierre: con el reparto `closed`, ni el encargado ni administración pueden crear, editar ni borrar sus gastos (403). Mover un gasto a otro reparto exige poder crear en el destino.

## Neto y dashboard

- Neto del reparto: `totals.net = cobrado − SUM(expenses.amount del reparto)` (`Delivery::getExpensesTotalAttribute`, `DeliveryResource::totals`).
- Dashboard de finanzas: `FinanceDashboardService::expensesTotal($from, $to, $filters)` delega en `Expense::totalAmount` (suma `expenses.amount` por `expenses.date`, sin duplicar la query de `finance/expenses`). Incluye gastos generales. Con filtro `owner_user_id`, solo cuentan los gastos de repartos de ese encargado (los generales no tienen encargado). Hoy `dashboard()` no devuelve gastos; el método queda público para los totales por mes.

## Compatibilidad de `expenses_amount`

- `deliveries.expenses_amount` y `expenses_notes` **no se borran ni se modifican**.
- `expenses_amount` en la respuesta de repartos es un campo calculado: igual a `expenses_total` (`SUM(expenses.amount)`).
- `expenses_amount` no se puede escribir: se ignora en `PUT /deliveries/{id}` (como `status`) y `PUT /deliveries/{id}/expenses` responde 410.
- Un reparto borrado borra sus gastos (cascade), igual que antes cuando el monto vivía en la fila del reparto.

## Migración de datos

`database/migrations/2026_12_11_100001_migrate_delivery_expenses_amount_to_expenses.php` (migración de Laravel con Eloquent, por lotes de 500):

- Cada `deliveries.expenses_amount > 0` crea un gasto: `category` según la nota (tabla abajo; `other` si no coincide), `payment_method = cash`, `date = delivery_date`, `amount = expenses_amount`, `notes = expenses_notes` (null si vacío), `delivery_id = id`, `user_id = owner_user_id` (el encargado; la columna no guarda quién cargó el monto).
- **Idempotente**: un reparto que ya tiene algún gasto en `expenses` se saltea. Correrla dos veces no duplica.
- `down()` es no-op. Para deshacer el esquema, el `down()` de la migración de creación borra la tabla.

### Categoría al copiar

La categoría sale de la nota guardada del gasto (`expenses.notes`, ya recortada). Comparación **exacta tras `LOWER(TRIM())`**: el collation de MySQL (`utf8mb4_unicode_ci`) ignora mayúsculas **y acentos**, así que la comparación se hace en PHP (`MigrateDeliveryExpensesAmountToExpenses::categoryForNotes`): solo se recortan espacios (como `TRIM`) y se pasa a minúsculas UTF-8 (como `LOWER`); después, igualdad estricta. Sin `LIKE`. Así `náfta` no matchea `nafta`, y un tab o un doble espacio interno no matchea. Notas que no están en la lista quedan en `other`; los mixtos que no están en la lista los parte el dueño a mano.

| Categoría | Notas |
|---|---|
| `fuel` | `gas`, `gas fiorino`, `nafta`, `nafta fiorino`, `combustible`, `30 nafta 21 gas`, `20 nafta 13.2 gas`, `gas 19400, nafta 20000`, `9600 gas hoy, 30000 nafta hoy, 16300 gas viernes`, `nafta moto, gas fiorino, nafta fiorino` |
| `vehicle_maintenance` | `gomeria fiorino`, `parche fiorino`, `aire gomas`, `liquido frenos`, `oblea ema` |
| `tolls` | `peaje` |
| `travel` | `gatorade`, `yogurt emi` |

- Gastos generales (sin reparto) no pasan por esta migración: quedan con `category` cargada por el usuario, o `other`.
- Si el reparto original tenía espacios o tabs al inicio, la nota se recorta antes de guardarse (`trim()` de PHP en la copia), y la categoría se calcula sobre esa nota ya recortada.

## Control antes y después de migrar

Solo lectura. Correr la primera consulta **antes** de migrar y guardar el resultado. Las demás, **después**, justo tras la migración y antes de cargar gastos nuevos (los gastos cargados después cambian las sumas a propósito).

```sql
-- ANTES (sin tabla expenses): gasto de repartos por mes, legacy.
SELECT DATE_FORMAT(delivery_date, '%Y-%m') AS mes,
       ROUND(SUM(expenses_amount), 2) AS gastos_repartos_legacy
FROM deliveries
GROUP BY mes
ORDER BY mes;

-- DESPUÉS 1: por reparto. Debe devolver 0 filas.
SELECT * FROM (
  SELECT d.id AS delivery_id,
         d.delivery_date,
         d.expenses_amount AS legacy_amount,
         COALESCE(e.total, 0) AS expenses_table_total,
         ROUND(d.expenses_amount - COALESCE(e.total, 0), 2) AS diferencia
  FROM deliveries d
  LEFT JOIN (
    SELECT delivery_id, SUM(amount) AS total
    FROM expenses
    WHERE delivery_id IS NOT NULL
    GROUP BY delivery_id
  ) e ON e.delivery_id = d.id
) x
WHERE ABS(diferencia) > 0.001;

-- DESPUÉS 2: por mes (gastos de repartos). La columna diferencia debe ser 0 en todas las filas.
SELECT l.mes,
       l.legacy,
       COALESCE(t.tabla, 0) AS tabla,
       ROUND(l.legacy - COALESCE(t.tabla, 0), 2) AS diferencia
FROM (
  SELECT DATE_FORMAT(delivery_date, '%Y-%m') AS mes, SUM(expenses_amount) AS legacy
  FROM deliveries
  GROUP BY mes
) l
LEFT JOIN (
  SELECT DATE_FORMAT(date, '%Y-%m') AS mes, SUM(amount) AS tabla
  FROM expenses
  WHERE delivery_id IS NOT NULL
  GROUP BY mes
) t ON t.mes = l.mes
ORDER BY l.mes;

-- DESPUÉS 3: cantidad de repartos y filas. Las dos diferencias deben ser 0.
SELECT (SELECT COUNT(*) FROM deliveries WHERE expenses_amount > 0)                       AS repartos_con_gasto_legacy,
       (SELECT COUNT(DISTINCT delivery_id) FROM expenses WHERE delivery_id IS NOT NULL)  AS repartos_con_gasto_tabla,
       (SELECT COUNT(*) FROM expenses WHERE delivery_id IS NULL)                         AS gastos_generales_informativo;
```

La consulta "por mes" compara contra el mismo cálculo que el dashboard de gastos de repartos. Los gastos generales (`delivery_id IS NULL`) no están en el legacy, así que aparecen solo en el total del dashboard.

## Riesgos

- Una vez en uso, el neto cambia con cada gasto cargado. Las consultas de control son válidas solo justo después de la migración.
- La migración no distingue gastos reales de `expenses_amount` de un valor cargado por error: copia todo lo `> 0`.
