# Architecture Decision Records (ADRs)

## ADR-001: PHP 8.4 puro + PSR-4 sin frameworks

- **Estado:** Aceptada
- **Fecha:** 2026-12-08

### Contexto
`php-clean-ledger` es una API backend para un libro mayor de doble partida con Optimistic Locking y RBAC. El foco principal del proyecto es mantener la lógica de dominio y las fronteras HTTP completamente explícitas, auditables, predecibles y libres de magia de frameworks.

### Decisión
1. Usar **PHP 8.4 puro** sin frameworks (sin Laravel ni Symfony) y con **cero dependencias de producción** en `composer.json` (`"require": { "php": "^8.4" }`).
2. Usar únicamente Composer para el autoloading **PSR-4** (`App\` -> `src/`, `Tests\` -> `tests/`) y herramientas de calidad en `require-dev`.
3. Aprovechar características nativas modernas del lenguaje: `declare(strict_types=1);` obligatorio en todos los archivos, clases `final readonly`, tipado estricto y objetos inmutables en la capa HTTP (`Request`, `Response`).
4. Mantener la infraestructura HTTP mínima (`Router`, `Kernel`, `JsonLogger`) con responsabilidades acotadas y composición explícita mediante inyección por constructor.

### Consecuencias
- **Positivas:**
  - Arranque instantáneo, bajo consumo de memoria y superficie de ataque mínima (sin cadena de dependencias transitivas en producción).
  - Control total sobre el ciclo de vida de cada petición, transacciones SQL, concurrencia y manejo de errores.
  - Tests deterministas y rápidos invocando `Kernel::handle()` directamente en memoria sin levantar un servidor HTTP.
- **Negativas / Trade-offs:**
  - Componentes como routing, validación, middlewares y serialización se implementan a medida, manteniendo el alcance estrictamente necesario para evitar sobreingeniería.

---

## ADR-002: PHPStan nivel 8 y manejo seguro de errores JSON

- **Estado:** Aceptada
- **Fecha:** 2026-12-08

### Contexto
En sistemas financieros/contables, los errores de tipos silenciosos y la exposición accidental de detalles internos (stack traces, rutas del servidor o mensajes SQL) representan riesgos críticos de integridad y seguridad.

### Decisión
1. Configurar **PHPStan (`^2.1`) en nivel 8** analizando `public/`, `src/` y `tests/` (`phpstan.neon`) como puerta de calidad obligatoria junto a **PHPUnit (`^11.5`)**.
2. Centralizar el manejo de excepciones no controladas en `App\Http\Kernel::handle()`:
   - Toda excepción `\Throwable` se captura antes de salir del kernel.
   - Los detalles técnicos (`exception`, `error_message`, `file`, `line`, `request_id`, `method`, `path`) se escriben exclusivamente en el logger estructurado (`JsonLogger`) a nivel `error`.
   - El cliente recibe siempre un payload JSON genérico y uniforme (`500 Internal Server Error`, `code: "internal_error"`) sin filtrar trazas ni detalles internos.
3. Propagar y sanear `X-Request-ID` en todas las respuestas (2xx, 4xx y 5xx):
   - Se valida el encabezado entrante contra `/^[A-Za-z0-9._-]{1,128}$/` para prevenir inyección de cabeceras o logs.
   - Si falta o es inválido, se genera un UUID v4 criptográficamente seguro (`random_bytes`).

### Consecuencias
- **Positivas:**
  - Detección temprana de nulos, contratos incompletos y tipos incompatibles antes de llegar a ejecución.
  - Trazabilidad extremo a extremo entre cliente y logs estructurados mediante `request_id` sin comprometer la seguridad en respuestas de error.
- **Negativas / Trade-offs:**
  - Requiere disciplina al anotar shapes de arrays y recursos (`@var`, `@param`, `@return`) para satisfacer nivel 8 sin recurrir a supresiones innecesarias.

---

## ADR-003: Doble partida, centavos enteros, PDO puro sin ORM y Optimistic Locking

- **Estado:** Aceptada
- **Fecha:** 2026-12-08

### Contexto
Un libro mayor financiero requiere exactitud aritmética absoluta, auditabilidad inmutable de cada movimiento y protección contra condiciones de carrera (doble gasto o sobreescrituras concurrentes) sin sacrificar rendimiento ni claridad en las consultas SQL.

### Decisión
1. **Doble partida inmutable (`ledger_transactions` + `ledger_entries`):** cada transferencia valida invariantes en el dominio puro (`Transfer`) y genera exactamente dos asientos inmutables (`-amount_cents` en origen y `+amount_cents` en destino) cuya suma es estrictamente `0`. Los asientos nunca se modifican ni eliminan.
2. **Montos en centavos enteros (`BIGINT` / `int`):** se prohíbe el uso de `float` para valores monetarios a fin de evitar errores de redondeo en punto flotante IEEE 754. PostgreSQL refuerza los límites con `CHECK (balance_cents >= 0)` y `CHECK (amount_cents <> 0)`.
3. **PDO puro sin ORM (`PdoFactory` + `LedgerRepository`):** se utiliza `PDO` nativo sobre PostgreSQL 16 con `ERRMODE_EXCEPTION`, `FETCH_ASSOC` y `EMULATE_PREPARES => false`, manteniendo control directo sobre transacciones (`beginTransaction`/`commit`/`rollBack`), consultas parametrizadas y sin dependencias externas.
4. **Optimistic Locking con columna `version`:** la actualización de débito exige `WHERE id = :id AND version = :expected_version AND currency = :currency AND balance_cents >= :min_balance`, incrementando `version = version + 1`. Si `rowCount() === 0`, el repositorio distingue explícitamente entre cuenta inexistente (`404`), conflicto de versión (`ConcurrencyConflictException` -> `409 Conflict`) y saldo insuficiente (`InsufficientFundsException` -> `422`).

### Consecuencias
- **Positivas:**
  - Garantía matemática de consistencia (suma cero en asientos y ausencia de sobregiros) reforzada tanto en dominio como en base de datos.
  - Alta concurrencia sin bloqueos pesimistas prolongados entre peticiones HTTP; el cliente recibe `409 Conflict` ante versiones obsoletas y puede recargar/reintentar de forma segura.
  - Cero magia oculta en SQL y rendimiento predecible.
- **Negativas / Trade-offs:**
  - Los clientes que invocan `POST /transfers` deben conocer y enviar `expected_from_version`, y gestionar reintentos en caso de `409 Conflict`.

---

## ADR-004: JWT nativo HS256, validación estricta de `alg` y RBAC + Ownership contra IDOR

- **Estado:** Aceptada
- **Fecha:** 2026-12-08

### Contexto
En una API financiera, exponer cuentas y transferencias únicamente por UUID es insuficiente frente a ataques de acceso horizontal (IDOR). Al mismo tiempo, el proyecto mantiene cero dependencias de producción (ADR-001), evitando librerías JWT externas y sus riesgos históricos de confusión de algoritmos.

### Decisión
1. **JWT `HS256` nativo (`App\Security\JwtService`):** implementación mínima sobre `hash_hmac('sha256', ...)` con comparación en tiempo constante vía `hash_equals()` para prevenir timing attacks. El secreto se lee desde `JWT_SECRET` (con fallback únicamente para desarrollo/tests).
2. **Validación estricta de cabecera y claims:** `verify()` exige exactamente 3 segmentos Base64URL válidos, `alg === 'HS256'` (rechazando ataques `alg: none` o confusión de algoritmos), `exp` vigente, `sub` no vacío y `role` perteneciente al enum `Role` (`user` | `admin`). Cualquier fallo lanza `UnauthorizedException` y devuelve `401` genérico (`{"error":"unauthorized"}`) sin revelar el motivo exacto.
3. **RBAC + Ownership (`AuthContext::canAccessOwner`):** `GET /health` y `GET /ready` son públicos; `GET /accounts/{id}` y `POST /transfers` exigen `Authorization: Bearer <token>`. Un usuario con rol `user` solo puede consultar o debitar cuentas donde `account.owner_id === auth.userId`; intentos sobre cuentas ajenas devuelven `403 Forbidden` (`{"error":"forbidden"}`). El rol `admin` puede auditar cualquier cuenta.

### Consecuencias
- **Positivas:**
  - Prevención directa de IDOR horizontal y vertical sin dependencias de terceros.
  - Autenticación stateless y determinista, fácil de probar en memoria mediante `Kernel` y desde CLI con `bin/issue-token.php`.
- **Negativas / Trade-offs:**
  - Al ser tokens simétricos stateless (`HS256`), la revocación inmediata antes de `exp` requeriría una denylist (p. ej., en Redis en futuros hitos) y una gestión cuidadosa de rotación de `JWT_SECRET` en producción.

---

## ADR-005: Auditoría transaccional inmutable, cliente Redis RESP nativo y Cache-Aside con invalidación doble

- **Estado:** Aceptada
- **Fecha:** 2026-12-08

### Contexto
En un libro mayor financiero, cada transferencia confirmada debe dejar un rastro de auditoría inseparable del movimiento contable (si la transferencia hace `ROLLBACK`, el log de auditoría tampoco debe existir; si hace `COMMIT`, el log debe existir garantizado). Además, las lecturas repetidas de saldo y últimos movimientos (`GET /accounts/{id}`) se benefician de caché en Redis 7, pero el caché nunca debe convertirse en un punto único de fallo ni debilitar los controles RBAC/Ownership ni agregar dependencias externas.

### Decisión
1. **Auditoría transaccional inmutable (`audit_logs`):** `LedgerRepository::executeTransfer()` inserta el evento `transfer.completed` (`actor_id`, `actor_role`, `resource_id`, `payload JSONB`) **dentro de la misma transacción PDO** que debita/acredita cuentas e inserta `ledger_transactions` y `ledger_entries`. La consulta `GET /audit-logs` queda restringida exclusivamente a `Role::ADMIN`.
2. **Cliente Redis RESP2 nativo sin dependencias (`App\Cache\RedisCache`):** implementado directamente sobre `stream_socket_client` con timeout agresivo (`0.2s`), manteniendo `"require": { "php": "^8.4" }` limpio. Cualquier fallo de red o timeout se captura, se registra como `warning` en `JsonLogger` y degrada elegantemente devolviendo `null`/`false`. En `GET /ready`, un fallo en PostgreSQL responde `503`, mientras que Redis degradado o deshabilitado mantiene `200` con `checks.redis: "degraded" | "disabled"`.
3. **Cache-Aside con invalidación doble y RBAC siempre activo:** `GET /accounts/{id}` consulta primero `account:{id}` en Redis (TTL 60s) exponiendo `X-Cache: HIT | MISS`, pero **siempre** ejecuta `AuthContext::canAccessOwner()` incluso en `HIT` antes de responder. Tras cada `COMMIT` exitoso en `POST /transfers`, se invalidan ambas claves (`account:{from_account_id}` y `account:{to_account_id}`) para evitar lecturas obsoletas en cualquiera de las dos cuentas.

### Consecuencias
- **Positivas:**
  - Trazabilidad auditable ACID sin desincronización entre movimientos contables y auditoría.
  - Lecturas rápidas con degradación elegante ante caídas de Redis y cero dependencias de producción.
  - Prevención intacta de IDOR tanto en cache `HIT` como en cache `MISS`.
- **Negativas / Trade-offs:**
  - El cliente RESP nativo cubre el subconjunto necesario (`PING`, `AUTH`, `SELECT`, `GET`, `SETEX`, `DEL`) y no contempla pipelining ni Redis Cluster; si en el futuro se requiriera topología distribuida compleja, la interfaz `CacheInterface` permite sustituir la implementación sin tocar rutas ni dominio.
