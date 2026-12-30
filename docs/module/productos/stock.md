# Stock

Movimientos de stock (ingresos/egresos), quién mantiene `products.stock` y cómo se valida el stock al cargar líneas de pedido.

Última revisión: 2026-12-24 (basado en el código actual)

## Modelo

- `stocks` (cabecera): `id`, `date`, `id_user`, `type` (`in` | `out`), `notes`, timestamps.
- `stock_details` (líneas): `id_stock`, `id_product`, `quantity`, `id_provider`, `price_purchase`, `due_date`, `bulto_reference`, `update_base_price` (`true` si la línea movió el costo base; `false` si no; `null` en líneas anteriores a 2026-12).
- `products.stock`: stock actual que leen el listado, el resource y el validador de pedidos.

`quantity` se guarda **con signo**: positivo en `in`, negativo en `out` (`App\Services\StockEntryService`, único lugar que inserta en `stock_details`).

## Quién escribe `products.stock`

Código, con métodos de modelo, dentro de la transacción de cada escritura. Hasta 2026-12 lo hacían 5 triggers de MariaDB, borrados en `2026_12_24_100000_drop_stock_triggers` (su `down()` los recrea).

| Escritura | Efecto en `products.stock` | Dónde | Antes (trigger) |
|---|---|---|---|
| Alta de `stock_details` | `+= quantity` (con signo: `out` resta) | `Stock_details::booted` (created) | `tr_update_stock` |
| Edición de `stock_details` | revierte la línea vieja y aplica la nueva | `Stock_details::booted` (updated) | — (quedaba mal) |
| Borrado de `stock_details` / `Stock::delete()` | `-= quantity` de cada línea | `Stock_details::booted` (deleted), `Stock::booted` | — (quedaba mal) |
| Alta de `order_details` | `-= quantity` | `Order_details::takeStock` | `tr_update_stock_af_order` |
| Edición de `order_details` (cantidad o producto) | devuelve la cantidad guardada al producto viejo y descuenta la nueva del nuevo | `Order_details::moveStockForEdit` | — (quedaba mal) |
| Borrado de `order_details` (y de un pedido entero) | `+= quantity` guardada | `Order_details::returnStock` | `tr_update_stock_af_delete_order` |
| Alta de producto | `stock = 0` (propio) o `-1` (terceros), ignora lo que venga | `Product::booted` (creating) | `tr_set_own_product_af_create_product` |
| Cambio de `own_product` | mismo reseteo | `Product::booted` (updating) | `tr_set_own_product_af_update_product` |

Detalles:

- `Product::moveStock` hace `UPDATE products SET stock = stock ± n` (atómico, sin leer antes; no toca `updated_at`). Incluye productos borrados (soft delete), como los triggers.
- `products.stock` es `INT` y `order_details.quantity` `DECIMAL(8,2)`: la base redondea cada movimiento igual que antes (10 − 1.5 = 8.5 → 9).
- Edición y borrado leen la línea guardada con `lockForUpdate` justo antes de escribir (el `OLD` real), aunque el modelo se haya cargado antes.
- Solo los caminos Eloquent mueven stock. `DB::table('order_details' | 'stock_details')->insert/update/delete` no: no usarlos.
- Borrar un pedido: `OrdersController::destroy` borra las líneas con `Order_details::destroy` (una por una) y después el pedido. `order_details.id_order` no tiene `ON DELETE CASCADE`, así que no hay borrado en cascada que saltee el stock.
- `stock_details.id_stock` y `stock_details.id_provider` eran `ON DELETE CASCADE`; ahora son `RESTRICT` (`2026_12_24_100001`). Borrar la cabecera sin pasar por `Stock::delete()`, o un proveedor con `forceDelete`, falla en vez de dejar el stock corrido.

### Terceros: stock infinito

Productos con `own_product = 0`: no se lleva stock. `products.stock` queda fijo en `Product::UNLIMITED_STOCK` (-1) y `moveStock` no lo mueve (`WHERE own_product = 1`). Antes los triggers les sumaban y restaban igual y el -1 se corría.

Cómo se decide "hay stock" para terceros (sin cambios):

- Listados con `in_stock=1`, tienda y categorías: `(stock > 0 AND own_product = 1) OR (stock <> 0 AND own_product = 0)`. Con -1 fijo, un producto de terceros siempre aparece. Antes, si los movimientos lo llevaban a 0, desaparecía.
- Validador de líneas de pedido: `own_product = 0` no valida stock.
- Inicio, bajo stock: solo `own_product = 1`.

Datos existentes: los terceros que hoy tienen otro valor se corrigen con `php artisan stock:reconcile` (ver abajo).

### Corrección de datos: `stock:reconcile`

Comando de una sola vez (no migración), para correr después del deploy:

```bash
php artisan stock:reconcile --dry-run          # terceros con stock distinto de -1
php artisan stock:reconcile                    # los pone en -1
php artisan stock:reconcile --dry-run --own    # además: propios cuyo stock no coincide con sus movimientos
php artisan stock:reconcile --own              # los recalcula: SUM(stock_details) - SUM(order_details)
```

`--own` asume que el stock arrancó en 0 al crear el producto y no sabe si el producto pasó de terceros a propio (ahí se reseteaba a 0 y la historia anterior no cuenta). Revisar el `--dry-run` antes.

## Endpoints

### `POST /api/v1/stock` — cargar movimiento

Body (`app/Http/Requests/StockFormRequest.php`):

| Campo | Regla |
|---|---|
| `type` | `required\|in:in,out` |
| `notes` | `nullable\|string` |
| `items` | `required\|array\|min:1` |
| `items.*.id_product` | `required\|integer\|exists:products,id` |
| `items.*.quantity` | `required\|integer\|min:1` (siempre positivo; el signo lo pone el controller) |
| `items.*.id_provider` | `required\|exists:providers,id` **solo si `type=in`** |
| `items.*.price_purchase` | `required\|numeric\|min:0` **solo si `type=in`** |
| `items.*.update_base_price` | `sometimes\|nullable\|boolean`, default `true`, **solo si `type=in`**. Ver [precios.md](precios.md#cuándo-se-recalcula). |

Ejemplo:

```json
{ "type": "in", "notes": "Remito 123",
  "items": [ { "id_product": 10, "quantity": 24, "id_provider": 3, "price_purchase": 850 } ] }
```

→ `stocks(type=in, id_user=<auth>, date=now AR)` + `stock_details(id_product=10, quantity=24, id_provider=3, price_purchase=850)`.

Con `type=out` y `quantity: 5` se guarda `quantity = -5`, sin proveedor ni costo.

Comportamiento a tener en cuenta:

- `date` = `Carbon::now()` en `America/Argentina/Buenos_Aires`; `created_at` usa el timezone de la app (`APP_TIMEZONE`, default `UTC`). Los historiales ordenan por `created_at`.
- Todo en una transacción: cabecera, líneas (`create()` una por una, con `created_at`) y actualización de precios.
- El servicio **no** suma `products.stock`: lo hace `Stock_details` al crear cada línea, en la misma transacción.
- `quantity` entero: **no se pueden cargar fracciones de kg** para productos `type_product = w`.
- Un `out` no valida contra el stock disponible (puede dejarlo negativo).
- `due_date` y `bulto_reference` nunca se escriben desde la API.
- Cualquier rol autenticado puede cargar movimientos.

### `GET /api/v1/stock` — listado

`Stock::getAll()`: join con `users`, `stock_details` y `products`, agrupado por `stocks.id`, con `details` = nombres de productos concatenados. Filtro opcional `?type=in|out`, `perPage` (default 40), orden `id DESC`.

### `GET /api/v1/stock/{id}` — detalle

Cabecera (`Stock::getByID`) + `details` (`Stock::getDetailsByID`). ⚠️ Posible bug: `getDetailsByID` hace **inner join** con `providers`; las líneas de un `out` tienen `id_provider` nulo, así que el detalle de un egreso probablemente vuelve vacío.

### `PUT` / `DELETE /api/v1/stock/{id}` — no soportado

Ambos devuelven siempre `405` (`StockController.php:115-127`):

```json
{ "message": "No se puede editar un movimiento de stock. Cargá un movimiento inverso." }
```

Motivo: que quede el historial. Para corregir se carga un movimiento de tipo contrario (ej. se cargó `in` 24 por error → cargar `out` 24 con nota).

`StockController::restore` sigue referenciando `Order` sin importar; no tiene ruta (código muerto).

## Validación al cargar líneas de pedido

`OrderDetailQuantityValidator::validateAmountAgainstProduct` (`app/Support/OrderDetailQuantityValidator.php`), invocado desde `OrderDetailsStoreRequest` y `OrderDetailsUpdateRequest` en un `after()` del validator.

`amount` = `weight` si el producto es `w` y `weight > 0`; si no, `quantity`. El error se asigna a `weight` o `quantity` según el tipo.

Reglas, en orden:

| # | Condición | Resultado |
|---|---|---|
| 1 | `amount <= 0` | "La cantidad debe ser mayor a 0" |
| 2 | `own_product = 1` y `amount > stock` | "Stock insuficiente. Disponible: N unidades/kg" |
| 3 | `own_product = 1`, `0 < stock < interval` | Solo se acepta `amount == stock` (vender el remanente) |
| 4 | `amount` no es múltiplo de `interval_quantity` | "La cantidad debe ser múltiplo de …" |

- `interval_quantity <= 0` se trata como 1.
- Comparaciones con epsilon relativo `1e-9`.
- `own_product = 0` **no valida stock**, solo el múltiplo.

Ejemplos (`own_product = 1`, `interval_quantity = 6`):

| `stock` | `amount` | Resultado |
|---|---|---|
| 30 | 12 | OK |
| 30 | 10 | Error: múltiplo de 6 |
| 30 | 36 | Error: stock insuficiente (30) |
| 4 | 4 | OK (remanente) |
| 4 | 2 | Error: remanente menor al intervalo, solo se puede agregar 4 |

Producto `w`, `interval_quantity = 0.5`, `stock = 3.2`: `weight = 1.5` OK; `weight = 1.2` error de múltiplo.

### Limitaciones

- Lee `products.stock` sin lock: dos pedidos concurrentes pueden tomar el mismo último stock (sobreventa).
- El `stock` leído ya refleja las líneas cargadas antes (se descuenta al guardar cada línea).
- En update, si el producto no cambia, se valida contra `stock + cantidad que la línea ya tenía`: subir de 8 a 10 con 2 disponibles pasa, y editar solo el descuento con stock 0 también.
- `stock` en la respuesta de `ProductResource` es el mismo valor, visible para todos los roles.

## Stock bajo

`min_stock` se guarda y se devuelve a admin/administracion. `Product::inLowStock()` (stock ≤ `min_stock`, `own_product = 1`) no tiene call sites: no hay endpoint de alertas de stock bajo en esta API.
