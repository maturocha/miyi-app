# miyi-app — Agent instructions

## Decisión de arquitectura

Las decisiones de stack y de aislamiento están en **[ADR-001](docs/adr/0001-stack-y-tenancy.md)** (aprobado el 2026-12-11).

Resumen:

- **Stack objetivo:** un monolito Laravel con PHP 8.3, Inertia y React/MUI en este repo. El front de Next se migra por partes y después se apaga.
- **Aislamiento:** una instancia por cliente (contenedor, base, `.env`, subdominio y backups propios), todas con la misma imagen y el mismo código.
- **Base de datos:** se mantiene MariaDB. PostgreSQL queda fuera del plan.
- **IA:** las capacidades del negocio son acciones de dominio de Laravel, expuestas como herramientas de un servidor MCP.
- **El código no sabe de qué cliente es:** nada propio de un cliente queda escrito en el código. Nombre, categorías, medios de pago y roles van por configuración.
- **Fases:** 0 (CI, tests contra MariaDB, esquema base, gastos), 1 (Laravel 13 con PHP 8.3 y Sanctum), 2 (front con Inertia), 3 (limpieza para producto), 4 (servidor MCP y agente de WhatsApp), 5 (revisión a unos 10 clientes).

## Stack actual

- **Backend**: Laravel **8.83** sobre **PHP 7.4.7**. Es el runtime de hoy, no un límite: la actualización está planificada en la Fase 1 del ADR y se hace de a una versión, con la suite contra MariaDB corriendo en cada salto.
- **DB**: MariaDB **10.5** (ver `docker-compose.local.yml`).
- **Auth**: JWT (`tymon/jwt-auth`), guard `api`. Se cambia a Sanctum en la Fase 1.
- **Frontend**: el panel React es un repo **separado**; este app expone la API JSON.

## Product domain

Wholesale / distribution style operations: **orders**, **stock**, **customers** and **ledger** (account movements), plus **catalog** and **deliveries**.

- **Orders** (`orders`, line items): status workflow, printing / vouchers, bulk status updates.
- **Customers**: CRUD; **account movements** (`account-entries`: charges, payments, adjustments, UI validation).
- **Catalog**: products, categories, providers, zones, neighborhoods, promotions.
- **Stock**: movements / inventory (`stock`), exports and summaries where applicable.
- **Deliveries** (`deliveries`): assign orders to a run, collections, expenses, close-out; tied to account movements and order status.
- **Expenses** (`expenses`): gastos, con categorías.
- **Users and roles** + JWT auth for the admin panel (React lives in another repo).

The SPA consumes this JSON API.

## Convenciones

- **Lógica de dominio en métodos de modelo.** Para código nuevo no se crean servicios: la lógica va en métodos del modelo (`app/Models/`). Los servicios existentes en `app/Services/` se mantienen.
- **Categorías como enum en código, string en la base.** Los valores válidos viven como constantes en `App\Models\Enums\` y la columna en la DB es `string`. Agregar una categoría es un cambio de código, no una migración de catálogo.
- **Datos propios de un cliente con comandos de una sola vez, no migraciones.** Cargas o correcciones de datos de un cliente se hacen con un comando artisan que corre una vez. Las migraciones son solo de estructura.

## Hard constraints

- **Hasta que se mergee la Fase 1 del ADR**, no usar sintaxis ni APIs de PHP 8+ (no `match`, named args, union types, `readonly`, `#[Attributes]`, nullsafe `?->`, etc.).
- Eloquent models live under **`App\Models\`** (`app/Models/`). **Enum-like** constants (status strings, `::all()` helpers) live under **`App\Models\Enums\`** (`app/Models/Enums/`) — not Eloquent models. Use `use App\Models\Enums\Foo;` for those.
- **No** subir secretos. Usar `.env` (no versionado) y `.env.example` como plantilla.

## Esquema de base de datos

- `database/schema/mysql-schema.sql` es el **esquema base**: la estructura completa (solo estructura, sin datos, sin triggers) más el registro de migraciones ya aplicadas.
- `php artisan migrate` sobre una base **vacía** carga ese archivo y después corre las migraciones pendientes. En una base que ya tiene la tabla `migrations` (producción, desarrollo) no se carga nada: solo corren las pendientes.
- Carga el archivo con el binario `mysql`. Por eso la imagen de la app trae `default-mysql-client`.
- No usar `php artisan schema:dump` sin revisar el resultado: incluye triggers, y el esquema base no los incluye.

## Common commands

```bash
# Local stack (PHP 7.4.7 FPM + nginx + MariaDB)
docker compose -f docker-compose.local.yml up -d

# Dependencies (named volume `miyi_vendor` — run once after clone / composer.json change)
docker compose -f docker-compose.local.yml run --rm app composer install

# Artisan
docker compose -f docker-compose.local.yml exec app php artisan migrate
docker compose -f docker-compose.local.yml exec app php artisan optimize:clear

# Tests rápidos (SQLite en memoria, nunca contra una base real)
docker compose -f docker-compose.local.yml exec app vendor/bin/phpunit
```

## Tests contra MariaDB

La CI (`.github/workflows/tests.yml`) corre en cada PR y en cada push a `master`:

1. `php artisan migrate` sobre una base vacía de MariaDB 10.5, y verifica que no quede ninguna migración pendiente.
2. La suite completa de PHPUnit contra MariaDB 10.5, con `phpunit.mariadb.xml`.

Para correr la misma suite en local, usar un MariaDB 10.5 **descartable** en un puerto libre. Nunca la base de desarrollo ni la de un cliente:

```bash
docker run -d --name miyi-test-db -e MYSQL_ROOT_PASSWORD=test -e MYSQL_DATABASE=miyi_test -p 33105:3306 mariadb:10.5

DB_HOST=127.0.0.1 DB_PORT=33105 DB_USERNAME=root DB_PASSWORD=test \
  vendor/bin/phpunit -c phpunit.mariadb.xml
```

- `phpunit.mariadb.xml` fuerza la base a `miyi_test`. La guarda de `tests/TestCase.php` rechaza cualquier base cuyo nombre no termine en `_test`, así que no es posible apuntar la suite a una base real.
- Cada test arma su propio esquema, como en SQLite. En MariaDB, `TestCase` borra todas las tablas antes de cada test.
- Los tests que dependen del driver deben escribirse para los dos (SQLite y MariaDB): comillas con la gramática (`DB::getQueryGrammar()`), y triggers con la sintaxis de cada driver.

## Architecture notes

- HTTP API under `/api/v1/...` (see `routes/api.php`). Controllers use legacy string actions; `RouteServiceProvider` sets `$namespace = 'App\Http\Controllers'`.
- Business logic in `app/Services/` (existing); new domain logic in model methods (see Convenciones). Policies in `app/Policies/`, observers in `app/Observers/` (registered in `AppServiceProvider`).
- **Stock en código, no en triggers.** `products.stock` lo mueven métodos de modelo dentro de la transacción de cada escritura: `Product::moveStock` (UPDATE atómico `stock = stock ± n`), llamado desde `Order_details` (alta, edición, borrado), `Stock_details` (alta, edición, borrado) y `Stock::delete()`. `Product` fija el stock inicial al crear y al cambiar `own_product` (0 propio, -1 terceros). Los 5 triggers de MariaDB se borraron en `2026_12_24_100000_drop_stock_triggers`. Productos de terceros (`own_product = 0`) tienen stock infinito: queda fijo en `Product::UNLIMITED_STOCK` (-1) y no se mueve. Escribir `order_details`/`stock_details` siempre con Eloquent (nada de `DB::table(...)->insert/update/delete` ni borrados en cascada): el query builder no mueve stock. `stock_details` tiene FKs RESTRICT para que un borrado en cascada no deje el stock corrido. Ver `docs/module/productos/stock.md`.
- **Removed**: Telescope, Spatie Backup cron, S3 flysystem adapter, dev-only packages (Ignition, Collision, Faker, etc.).
- **Tests**: `tests/Feature` with PHPUnit 9 (`require-dev`). Cada test arma su esquema con `tests/Concerns/BuildsLedgerSchema.php` (columnas reales de producción, con las migraciones reales de ledger, repartos y gastos). El esquema base completo está en `database/schema/mysql-schema.sql`.

## What not to churn

- Do not edit committed bundles under `public/js/` unless rebuilding assets is part of the task.
- Do not commit secrets; use `.env` (not tracked) / `.env.example` for templates.
