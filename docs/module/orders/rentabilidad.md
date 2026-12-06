# Pedidos — costo por línea y rentabilidad

Costo guardado en cada línea de pedido (`order_details.cost_unit`) y reporte de rentabilidad por producto (`GET /reports/profitability`).

Última revisión: 2026-12-06 (basado en el código actual)

## Costo de la línea (`order_details.cost_unit`)

| | |
|---|---|
| Columna | `cost_unit DECIMAL(12,2) NULL` (migración `2026_12_06_100000`). Misma escala que `products.price_purchase` (`DOUBLE(8,2)`) y `product_prices.price_purchase`. |
| Qué guarda | `products.price_purchase` vigente al **crear o editar** la línea (cualquier edición, también si cambia el producto). |
| Productos por peso | Costo **por kg**, igual que `price_unit`. |
| `NULL` | Costo desconocido: líneas anteriores al corte del backfill, o producto con costo 0 o vacío (un costo 0 daría margen 100 %). |
| Dónde se escribe | `Order_details::booted()` → `snapshotCost()` en el evento `saving` del modelo. Las líneas solo se crean y editan en `OrdersDetailsController` (`create`, `fill` + `update`). No hay inserts masivos ni `DB::table('order_details')` que escriban líneas. |
| Visibilidad | No es fillable (el cliente no lo puede mandar) y está en `$hidden`: no sale en `/details`, `/orders/{id}` ni en ningún JSON. Solo se usa en el reporte. |

```
costo de la línea = cost_unit × cantidad
cantidad = weight   si type_product = 'w' y weight > 0   (kg)
           quantity en cualquier otro caso
```
Es la misma cantidad que usa `calculateFinalPrice` para `price_final`.

Ejemplo: queso por peso, `price_purchase` 8000/kg, línea de 2,5 kg a 10000/kg → `cost_unit` 8000, `price_final` 25000, costo de la línea 20000.

⚠️ Si una línea se edita días después (por ejemplo, el peso real al entregar), toma el costo del día de la edición, no el del pedido.

## Backfill (`2026_12_06_100001_backfill_order_details_cost_unit`)

Solo líneas con `cost_unit NULL` de pedidos con `orders.date >= 2026-11-01`. Las anteriores quedan en `NULL`.

Fecha del pedido: `orders.date` (columna `DATE`; la que ponen `OrdersController@store` y `PUT /orders/{id}`, y la que filtran todos los reportes).

Elección del costo, por línea, sobre `product_prices` del producto ordenado por `valid_from, id`:

1. Se ignoran las filas de **estado actual** del backfill de precios (`source = backfill`, `id_stock_detail NULL`) cuya `valid_from` cae el mismo día que su `created_at`: esa fecha es la del backfill, no la de un cambio de precio.
2. La última fila con `DATE(valid_from) <= orders.date`. Un cambio del mismo día cuenta como vigente (`orders.date` no tiene hora).
3. Si no hay ninguna anterior: la más vieja del producto (si solo existe la fila ignorada, esa).
4. Costo <= 0 o producto sin historial: queda `NULL`.

Ejemplo: filas 800 (2026-10-01), 900 (2026-11-15 18:00) y estado actual 950 (valid_from y created_at 2026-12-04, ignorada). Pedido del 10/11 → 800; del 15/11 → 900; del 05/12 → 900.

- Lee con Eloquent por lotes de 1000 (keyset por `order_details.id`) y escribe `UPDATE ... WHERE id IN (...) AND cost_unit IS NULL` agrupado por costo con el query builder base: sin eventos del modelo, sin tocar `updated_at`, totales, cargos ni saldos.
- Idempotente: una segunda corrida completa 0.
- Requiere `product_prices` ya backfilleada (`2026_12_01_100003`, corre antes por orden de nombre).
- `down()` no-op: no se distingue lo que escribió el backfill de los snapshots de la app. El `down()` de `2026_12_06_100000` borra la columna.

### Prueba en una copia de la base local (2026-12-06)

MariaDB 10.5 en un contenedor propio sobre una copia del volumen local (438.916 líneas, 67.488 pedidos, `product_prices` ya backfilleada), borrada al terminar. `php artisan migrate`:

| | |
|---|---|
| `ALTER TABLE` (agregar `cost_unit`) | 40 ms (columna nueva al final, instantánea en MariaDB 10.5) |
| Backfill | **0,77 s**; 3177 líneas de 600 pedidos completadas, **0 en `NULL`** |
| Segunda corrida | 0 completadas, 0,01 s |
| Líneas anteriores al corte con costo | 0 |
| `updated_at` de líneas, checksums de `orders`, `account_entries`, `customers`, `product_prices` | sin cambios |
| Distinto del costo actual del producto | 297 de 3177 líneas (cambiaron de costo después del pedido) |
| Por fallback a la fila más vieja | 1 línea (producto sin fila anterior a la fecha del pedido) |

`GET /reports/profitability` de noviembre sobre esa copia: 40 ms, 179 productos; de 12 meses, 139 ms (con 37.149 líneas excluidas por no tener costo, todas anteriores al corte).

## Reporte (`GET /api/v1/reports/profitability`)

`ReportsController@profitability` → `App\Services\ProfitabilityReportService`.

**Permisos**: admin (1) y administración (4), los roles que ven `price_purchase`. Otro rol → `403`; sin token → `401`.

**Parámetros** (query string):

| Param | Regla |
|---|---|
| `from` | Requerido, `Y-m-d` |
| `to` | Requerido, `Y-m-d`, `>= from`. Rango máximo 366 días inclusive (como el dashboard de finanzas) |
| `id_product` | Opcional, entero |
| `id_category` | Opcional, entero (`products.id_category`) |

Errores de validación: `422` con el formato estándar de Laravel `{ message, errors: { campo: [..] } }`.

**Qué entra**: líneas de pedidos con `orders.status = delivered` y `orders.date` entre `from` y `to` (ambos inclusive). Solo el estado del pedido; no mira `delivery_orders`.

**Fórmulas** (por línea, se suman en SQL agrupando por producto):

```
ingreso = price_final × (1 − orders.discount / 100)
costo   = cost_unit × cantidad            (cantidad: kg en productos por peso)
margen  = ingreso − costo
margen % = margen / ingreso × 100         (null si ingreso = 0)
```

- `price_final` ya trae el descuento de línea (y el de la promoción). El descuento general del pedido (`orders.discount`, %) se prorratea por importe de línea, que es lo mismo que aplicarle el % a cada línea: `total_bruto × discount / 100` en `recalculateTotals`.
- El envío (`delivery_cost`) **no** entra en el margen.
- Las líneas con `cost_unit NULL` no entran en productos ni totales; se cuentan en `excluded` con su ingreso (misma fórmula).
- Importes redondeados a 2 decimales al final (los totales se calculan sin redondear y se redondean una vez).
- Productos ordenados por ingreso descendente, desempate por nombre. Producto sin categoría (o borrada): `id_category` y `category` en `null`.

Ejemplo (el del test): pedido entregado con 10 % de descuento y 2000 de envío, Yerba 10 u por 12000 (costo 1000/u) y Queso 2,5 kg por 5000 (costo 1200/kg); otro pedido entregado sin descuento, Yerba 5 u por 6000 y una línea de Yerba sin costo por 1200.

| Producto | Cantidad | Ingreso | Costo | Margen | % |
|---|---|---|---|---|---|
| Yerba | 15 u | 12000 × 0,9 + 6000 = 16800 | 15000 | 1800 | 10,71 |
| Queso | 2,5 kg | 5000 × 0,9 = 4500 | 1200 × 2,5 = 3000 | 1500 | 33,33 |
| **Total** | | 21300 | 18000 | 3300 | 15,49 |

Excluidas: 1 línea, 1200 de ingreso.

**Respuesta `200`**:

```json
{
  "meta": { "from": "2026-11-01", "to": "2026-11-30", "id_product": null, "id_category": null, "order_status": "delivered" },
  "products": [
    { "id_product": 1, "product_name": "Yerba", "type_product": "u", "unit": "u",
      "id_category": 2, "category": "Almacén", "lines": 2, "quantity": 15.0,
      "revenue": 16800.0, "cost": 15000.0, "margin": 1800.0, "margin_pct": 10.71 },
    { "id_product": 7, "product_name": "Queso", "type_product": "w", "unit": "kg",
      "id_category": 3, "category": "Fiambrería", "lines": 1, "quantity": 2.5,
      "revenue": 4500.0, "cost": 3000.0, "margin": 1500.0, "margin_pct": 33.33 }
  ],
  "totals": { "lines": 3, "revenue": 21300.0, "cost": 18000.0, "margin": 3300.0, "margin_pct": 15.49 },
  "excluded": { "lines_without_cost": 1, "revenue": 1200.0 }
}
```

`unit`: `kg` si `type_product = 'w'`, si no `u`. Los totales no suman cantidades (mezclarían unidades y kg).

## Tests

`tests/Feature/OrderLineCostTest.php` (snapshot al crear y editar, cambio de producto, por peso, costo 0, no se expone; backfill: corte, elección de fila, fallback, idempotencia, lotes, sin efectos) y `tests/Feature/ProfitabilityReportTest.php` (solo entregados, prorrateo del descuento, envío afuera, excluidas, margen %, filtros, permisos, validación).

SQLite no prueba: la aritmética `DOUBLE` de MariaDB en `price_final`, el plan de ejecución con los índices reales, ni el `ALTER TABLE` sobre la tabla grande (medidos en la copia de arriba). En SQLite `discount / 100` es división entera si `discount` es entero; por eso la query usa `100.0`.

## Riesgos / deuda

- Las líneas anteriores a 2026-11-01 no tienen costo: un rango que las incluya las informa en `excluded`.
- El costo es tan bueno como `products.price_purchase`: si el costo base no se actualiza al comprar (`update_base_price = false` o carga sin costo), la línea toma el costo viejo.
- El dashboard de finanzas (`FinanceDashboardService::byProduct`) calcula su `revenue_total` como `price_final × (1 − od.discount/100) × (1 − o.discount/100)`, o sea que vuelve a aplicar el descuento de línea, que `price_final` ya trae. Además filtra `whereBetween('o.date', [from, to])`. Este reporte no lo reutiliza; ⚠️ a confirmar si el dashboard está mal.
