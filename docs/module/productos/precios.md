# Precios

Cómo se calculan `price_unit` (mayorista) y `price_min` (minorista), cuándo se recalculan y cómo se usan en las líneas de pedido.

Última revisión: 2026-12-01 (basado en el código actual)

## Fórmula

Único lugar donde se calculan y se escriben: `App\Services\ProductPriceService` (`salePrices()`). `ProductFormRequest::prepareForValidation` lo usa para completar `price_unit`/`price_min` antes de validar, y `saveProduct()` los vuelve a calcular al guardar.

```
price_unit = price_purchase + price_purchase * percentage_may / 100    // mayorista
price_min  = price_purchase + price_purchase * percentage_min / 100    // minorista
```

- Se formatea con `number_format(x, 2, '.', '')` → redondeo a 2 decimales (half-up de PHP).
- Se ejecuta solo si llegan los tres (`price_purchase`, `percentage_may`, `percentage_min`) no nulos. Como los tres son `required`, en la práctica siempre se recalcula y **los `price_unit`/`price_min` que mande el frontend se ignoran**.
- Los porcentajes son **recargo sobre costo** (markup), no margen sobre precio de venta. Máximo 100 % por validación.
- ⚠️ `products.percentage_may/min` son `DOUBLE(4,2)` en la base: 100 se guarda como 99.99 (con `strict=false`, sin error). El precio de venta y el historial sí usan 100.

### Ejemplos

| `price_purchase` | `percentage_may` | `percentage_min` | `price_unit` (may.) | `price_min` (min.) |
|---|---|---|---|---|
| 1000 | 20 | 45 | 1200.00 | 1450.00 |
| 833.33 | 15 | 30 | 958.33 (958.3295) | 1083.33 (1083.329) |
| 500 | 0 | 100 | 500.00 | 1000.00 |

Un margen de venta del 60 % sobre precio (costo 400, venta 1000 = recargo 150 %) no es representable: excede `max:100`.

## Cuándo se recalcula

| Evento | ¿Recalcula precios? |
|---|---|
| `POST /products` | Sí |
| `PUT/PATCH /products/{id}` | Sí (con los valores enviados; el request exige todos los campos) |
| Ingreso de stock (`POST /stock`, `type=in`) | Por línea, si `update_base_price` (default `true`) y costo > 0: el costo de la línea pasa a ser el costo base y se recalculan los precios con los porcentajes actuales (`StockEntryService` → `ProductPriceService::applyPurchaseCost`). Con `update_base_price=false` solo queda el costo real en `stock_details.price_purchase`. Antes lo hacía el trigger `tr_update_purchase_price_af_stock` (borrado en `2026_12_01_100002`). |
| Cambio de promociones | No. Las promociones actúan como `discount` de la línea, no sobre el precio del producto. |
| Job/command programado | No existe. |

## Historial de precios

Tabla `product_prices`: una fila por cada cambio de costo base, porcentajes o precios de venta. La escribe `ProductObserver` (`created`, y `updated` si cambió alguno de esos campos por valor numérico), con `source`:

| `source` | Cuándo | `id_user` | `id_stock_detail` |
|---|---|---|---|
| `manual_edit` | Alta/edición del producto | usuario autenticado | `null` |
| `stock_in` | Ingreso con `update_base_price` y costo > 0 | quien cargó el stock | línea de stock |
| `backfill` | Migración `2026_12_01_100003` | quien cargó el stock / `null` | línea / `null` (estado actual) |

Las filas `backfill` de ingresos tienen `is_approximate = true`: el costo es real pero los precios de venta se calcularon con los porcentajes vigentes al hacer el backfill.

Lectura: `history_prices` en `GET /products/{id}` (últimos 20 + `history_prices_total`) y `GET /products/{id}/price-history?page=&per_page=` (default 20, máx. 100; solo admin/administracion; `{ data, meta: {current_page, last_page, per_page, total} }`). Cada fila:

```json
{ "id": 1, "price_purchase": 1100.0, "percentage_min": 45.0, "percentage_may": 20.0,
  "price_min": 1595.0, "price_unit": 1320.0, "valid_from": "2026-12-01 10:00:00",
  "source": "stock_in", "is_approximate": false, "user": { "id": 3, "name": "Ana" },
  "id_stock_detail": 43418, "date": "2026-12-01 10:00:00", "price": 1100.0 }
```

`date` y `price` son alias de `valid_from` y `price_purchase` (formato anterior de `history_prices`).

## Uso en líneas de pedido

- `order_details.price_unit` **lo envía el frontend** (`OrderDetailsStoreRequest.php:26`: `required|numeric|min:0.01`). El backend no lo compara con `products.price_unit` ni `price_min`, ni decide qué lista corresponde al cliente.
- ⚠️ A confirmar: qué lista (mayorista/minorista) elige el frontend y si depende de `customers.type`. En el backend no hay ninguna referencia a `customers.type` para precios.
- Importe de la línea (`Order_details::calculateFinalPrice`, `app/Models/Order_details.php:33-46`):

```
price_final = round(cantidad * price_unit * (1 - discount / 100), 2)
cantidad    = weight   si type_product = 'w' y weight > 0
            = quantity en cualquier otro caso
```

Ejemplo: producto `w`, `weight = 2.35` kg, `price_unit = 1200`, `discount = 10` → `2.35 * 1200 = 2820` → `2820 * 0.9 = 2538.00`.

El `discount` puede venir del frontend o de una promoción (ver [promociones.md](promociones.md)).

## Otros campos que afectan la venta

| Campo | Efecto |
|---|---|
| `interval_quantity` | La cantidad/peso de la línea debe ser múltiplo (ver [stock.md](stock.md#validación-al-cargar-líneas-de-pedido)). No afecta el precio. |
| `bulto` | Solo informativo en backend (listados y exporte). No hay precio por bulto. |
| `type_product` | `w`: el precio se multiplica por `weight` (kg). `u`: por `quantity`. |
| `show_store` / `price_min` | Las queries de tienda (`Product::inStockStore`, `Category::BySlug`) exponen `price_min` como `price`, pero no tienen call sites en esta API (código muerto). |

## Puntos a tener en cuenta

- Precio de venta y costo los puede reescribir cualquier rol autenticado (no hay autorización en `ProductFormRequest`).
- `price_purchase` acepta negativos (`numeric` sin `min`).
- Si `price_purchase` llega como texto no numérico, la suma en `prepareForValidation` corre antes de la validación: en PHP 7.4 genera un warning "A non-numeric value" que Laravel convierte en excepción → ⚠️ probable 500 en vez de 422.
