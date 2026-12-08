# php-clean-ledger — Context Map

API backend ligera en **PHP 8.4 puro** (cero frameworks, cero deps de producción) para libro mayor de doble partida con Optimistic Locking, RBAC, auditoría transaccional y caché Redis RESP nativo.

## Estado actual
- **Hito 1 (Base HTTP + Observabilidad):** Completado.
- **Hito 2 (Dominio Doble Partida + PDO PG16 + Optimistic Locking):** Completado.
- **Hito 3 (Seguridad RBAC + Ownership anti-IDOR + JWT HS256):** Completado.
- **Hito 4 (Auditoría inmutable + Redis Cache-Aside RESP nativo + CI):** Completado.

## Reglas no negociables
- `"require": { "php": "^8.4" }` sin paquetes de producción; `declare(strict_types=1);` en todo archivo PHP.
- Clases `final readonly`, tipado estricto, PHPStan nivel 8 (`make stan`) y PHPUnit 11.5 (`make test`).
- Centavos enteros (`int`/`BIGINT`), doble partida suma cero, Optimistic Locking (`version`), auditoría en la misma TX PDO.
- JWT `HS256` nativo (`hash_hmac` + `hash_equals`), RBAC/Ownership siempre aplicado (incluso en `X-Cache: HIT`), degradación elegante si Redis cae.

## Mapa de archivos
- `public/index.php` — Front controller mínimo; conecta `Routes`, `JwtService`, `RedisCache`, repo lazy y `Kernel`.
- `src/Http/` — `Request`, `Response`, `Router`, `Routes` (`/health`, `/ready`, `/accounts/{id}`, `/transfers`, `/audit-logs`), `Kernel`.
- `src/Security/` — `Role`, `AuthContext` (`canAccessOwner`), `JwtService` (HS256), `Exception/{Unauthorized,Forbidden}Exception`.
- `src/Domain/` — `Currency`, `Account`, `LedgerEntry`, `Transfer` (par suma cero), `Exception/*`.
- `src/Database/` — `PdoFactory`, `LedgerRepositoryInterface`, `LedgerRepository` (TX PDO + Optimistic Locking + `audit_logs`).
- `src/Cache/` — `CacheInterface`, `RedisCache` (RESP2 sobre `stream_socket_client`, timeout 0.2s, degradación elegante).
- `src/Observability/` — `LoggerInterface`, `JsonLogger` (NDJSON a stream/`stderr`).
- `bin/issue-token.php` — CLI para emitir JWT de prueba. `migrations/` — `001_init.sql`, `002_audit_logs.sql`.
- `tests/` — `Http/`, `Security/`, `Domain/`, `Cache/`, `Database/`, `Integration/`. `.github/workflows/ci.yml` — CI PG16 + Redis 7.
- `docs/DECISIONS.md` — ADR-001 a ADR-005. `docker-compose.yml` / `Makefile` — PG16 + Redis 7.

## Comandos rápidos
- `make up && make migrate` — Levanta PostgreSQL 16 + Redis 7 y aplica `migrations/*.sql`.
- `DATABASE_URL=postgres://ledger:ledger_dev@127.0.0.1:5432/ledger REDIS_URL=redis://127.0.0.1:6379/0 make test`
- `make stan` / `php bin/issue-token.php <user_id> <user|admin>`
