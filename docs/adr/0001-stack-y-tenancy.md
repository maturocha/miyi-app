# ADR-001: Stack y modelo de aislamiento para un sistema comercial

- **Estado:** aprobado por el dueño el 2026-12-11
- **Fecha:** 2026-12-11
- **Decide:** el dueño. **Propone:** Miyi Lead.

## Contexto

Hoy el sistema son dos repos y dos lenguajes, y cada uno se despliega en un lugar distinto:

- **Backend:** `miyi-app`, con Laravel 8 sobre PHP 7.4 y MariaDB 10.5, en un droplet de DigitalOcean.
- **Frontend:** `miyi-dashboard-frontapp`, con Next 15, React 18 y MUI, en Vercel Hobby.

**Qué tiene el front:**

- **Tamaño:** 55 páginas, 271 archivos y unas 43 mil líneas de TypeScript.
- **Cómo funciona:** es una SPA del lado del cliente. 167 archivos son `use client`, no hay server actions y la única ruta de servidor es la de next-auth.
- **Datos:** los pide con axios y SWR a la API de Laravel, con login JWT (`tymon/jwt-auth`).
- **Uso de Next:** `next/navigation`, `next/link`, next-auth, un middleware y unos pocos `next/image` y `next/dynamic`.

**Base técnica actual:**

- No hay CI.
- Los tests corren en SQLite, no contra la base real.
- Las migraciones no arman el esquema completo.
- PHP 7.4 no tiene soporte de seguridad desde 2022.
- Hay migraciones con datos propios de Miyi, por ejemplo `close_delivery_3_status_only` y el mapeo de notas de gastos.

**Objetivos:**

- Simplificar el stack.
- Trabajar IA first, tanto en la operación (agentes, MCP, WhatsApp) como en el desarrollo con agentes de código.
- Vender el sistema a otros clientes, con aislamiento entre ellos.
- **Escala esperada:** menos de 10 clientes en 12 meses, que el dueño suma a mano.

## Decisión

1. **Stack:** un monolito Laravel, actualizado a Laravel 13 con PHP 8.3, con Inertia, React y MUI en un solo repo (`miyi-app`). El front de Next se migra por partes y después se apaga.
2. **Aislamiento:** una instancia por cliente. Cada cliente tiene su contenedor, su base, su `.env`, su subdominio y sus backups, y todos usan la misma imagen y el mismo código.
3. **Base de datos:** se mantiene MariaDB. PostgreSQL queda fuera del plan.
4. **IA:** las capacidades del negocio son acciones de dominio de Laravel y se exponen como herramientas en un servidor MCP. Las usan el dueño desde Claude, el equipo y el agente de WhatsApp, siempre limitadas a la instancia del cliente. Las reglas de negocio (descuento máximo, crédito, stock) viven en esas acciones, no en el prompt.
5. **El código no sabe de qué cliente es:** nada de Miyi queda escrito en el código. El nombre, la tienda, las categorías, los medios de pago y los roles van por configuración. Los datos propios de cada cliente se cargan con comandos que corren una sola vez, no con migraciones.
6. **Agente de ventas: MVP en Laravel, Python cuando haga falta.** El MVP usa el Laravel AI SDK dentro del monolito. Para que pasar a Python sea reescribir solo la orquestación:
   - las herramientas del agente son las mismas acciones de dominio que expone el MCP;
   - la orquestación (prompt, loop, elección de herramientas) vive en un módulo propio (`app/Agents/Sales`);
   - conversaciones, estado de la venta y memoria por cliente se guardan en tablas propias;
   - cada mensaje, herramienta llamada y decisión queda registrado desde el día uno;
   - WhatsApp entra por un webhook de Laravel que le pasa el mensaje al agente.

   Se pasa a un servicio en Python (FastAPI con LangGraph o Pydantic AI, consumiendo el MCP de Laravel) cuando aparezca alguna de estas: flujos con muchas ramas o aprobación humana que en Laravel cueste seguir, recomendaciones o predicción de recompra con ML, evaluaciones automáticas a escala, o una limitación concreta del Laravel AI SDK.

## Alternativas descartadas

- **Agente en Python o TypeScript desde el arranque:** más ecosistema (LangGraph, evaluaciones, ML), pero suma un servicio y un lenguaje antes de saber si hace falta. Queda como paso siguiente, con las condiciones del punto 6.
- **LangChain:** muchas abstracciones y cambios entre versiones. Si se pasa a Python, LangGraph o Pydantic AI.
- **Reescribir todo en TypeScript (Next full-stack):**
  - Tiene un solo lenguaje y es donde mejor rinden los agentes de código.
  - Pero obliga a reescribir la lógica de plata (cuenta corriente, ledger, repartos), que ya está probada.
  - Son meses sin valor nuevo, y Vercel Hobby no permite uso comercial ni procesos largos.
- **Monorepo manteniendo Next:** es barato, pero sigue habiendo dos deploys, JWT, CORS y Vercel. Solo conviene como paso intermedio si el upgrade de Laravel se estira.
- **Una app con una base por cliente (`stancl/tenancy`):** conviene a partir de 10 clientes, más o menos. Se pasa a este modelo cuando operar varias instancias cueste más que el cambio.
- **Una app con `tenant_id` en todas las tablas:** es para cientos de clientes con alta self-service. Implica tocar todas las queries, y un bug puede mezclar datos de dos clientes.
- **Migrar a PostgreSQL:** solo se justifica con `tenant_id` o con esquemas por cliente, o si se necesita pgvector a escala. Es el paso más riesgoso, porque requiere:
  - reescribir el SQL atado a MySQL (166 comillas invertidas, 13 `DATE_FORMAT`, 3 `GROUP_CONCAT`, 1 trigger);
  - completar el esquema;
  - cortar producción para pasar los datos.

## Consecuencias

**A favor:**

- Un repo, un deploy (Docker en DigitalOcean), un login con sesión y Sanctum, sin CORS ni JWT.
- Se sale de Vercel, y con eso se termina el problema de uso comercial.
- Un agente de código ve el back y el front juntos, y los PRs cambian el contrato de los dos lados a la vez.
- El aislamiento entre clientes es total desde el primer día, sin tocar las queries.

**En contra:**

- Migrar el front lleva unas 2 a 4 semanas de un freelance con agentes.
- Operar una instancia por cliente crece con cada cliente: deploys, backups y actualizaciones de a uno, que hay que automatizar.
- Se pierden SSR y la optimización de imágenes de Next, que un panel interno no necesita.

**Riesgos y mitigación:**

- **Upgrade de Laravel:** se hace de a una versión, con la suite contra MariaDB real y CI en cada salto.
- **Migración del front:** por partes. Next sigue en producción hasta que estén todas las páginas.
- **Instancias:** plantilla de docker-compose, script de alta de cliente y deploy de todas las instancias con un solo comando.

**Rollback:** cada fase se puede revertir por separado. Hasta el corte final, el front de Next sigue desplegado.

## Fases

0. **Desplegar gastos y armar la base para IA:**
   - CI en GitHub Actions;
   - tests contra MariaDB;
   - esquema base completo;
   - `AGENTS.md` y docs por módulo.
1. **Laravel 13 con PHP 8.3:** se saca JWT y se pasa a Sanctum.
2. **Front con Inertia en `miyi-app`:** por partes, con la configuración por cliente desde el arranque, y después se apaga Next y Vercel.
3. **Limpieza para producto:**
   - lo propio de Miyi pasa a configuración y a comandos de una sola vez;
   - plantilla de instancia y script de alta;
   - backups por cliente.
4. **Servidor MCP y MVP del agente de WhatsApp en Laravel** (punto 6 de la decisión):
   - cada cliente con su número de WhatsApp Business;
   - consumo de IA medido por cliente.
5. **Revisión:** al llegar a unos 10 clientes, se reevalúa pasar a una base por cliente o a PostgreSQL.

**Pendientes del lado del negocio:** contrato, tratamiento de datos personales (Ley 25.326) y precio.
