# php-clean-ledger

[![CI](https://github.com/Pablo32s/php-clean-ledger/actions/workflows/ci.yml/badge.svg)](https://github.com/Pablo32s/php-clean-ledger/actions/workflows/ci.yml)

API backend ligera, estricta e idiomática en **PHP 8.4 puro** (cero frameworks y **cero dependencias de producción**) para un libro mayor financiero de doble partida con **Optimistic Locking**, **RBAC + prevención de IDOR**, **auditoría transaccional inmutable** y **caché Cache-Aside sobre Redis 7** con cliente RESP nativo.

## Arquitectura y principios clave

- **PHP 8.4 puro y cero dependencias en producción** (`"require": { "php": "^8.4" }`): `declare(strict_types=1);`, clases `final readonly`, tipado estricto y autoloading PSR-4 ([ADR-001](docs/DECISIONS.md)).
- **Calidad estática y errores seguros**: PHPStan nivel 8 sobre `bin/`, `public/`, `src/` y `tests/`, propagación saneada de `X-Request-ID`, logging estructurado NDJSON y respuestas `500` sin leaks ([ADR-002](docs/DECISIONS.md)).
- **Doble partida en centavos enteros + Optimistic Locking**: montos siempre como `int`/`BIGINT`, cada transferencia genera 2 asientos inmutables (`-amount` y `+amount`, suma cero) en transacción PDO sobre PostgreSQL 16 con control de versión optimista (`409 Conflict` ante versión obsoleta) ([ADR-003](docs/DECISIONS.md)).
- **Seguridad RBAC + Ownership (anti-IDOR) + JWT HS256 nativo**: firma/verificación con `hash_hmac('sha256')` y `hash_equals()`, rechazo explícito de `alg: none` y control de propiedad en cuentas y transferencias ([ADR-004](docs/DECISIONS.md)).
- **Auditoría inmutable transaccional + Redis Cache-Aside RESP2 nativo**: `transfer.completed` se persiste en `audit_logs` dentro de la misma transacción PDO; cliente Redis sin paquetes externos sobre `stream_socket_client` (timeout `0.2s`), invalidación doble tras `COMMIT`, RBAC siempre validado incluso en `X-Cache: HIT` y degradación elegante si Redis no está disponible ([ADR-005](docs/DECISIONS.md)).

```text
HTTP Request (X-Request-ID + Bearer JWT)
  └─▶ public/index.php ─▶ Kernel (logging NDJSON + error handling)
        └─▶ Router / Routes (JWT HS256 + RBAC/Ownership)
              ├─▶ RedisCache (RESP2 nativo, Cache-Aside 60s, degradación elegante)
              ├─▶ Domain (Currency, Account, LedgerEntry, Transfer suma cero)
              └─▶ LedgerRepository (PDO PG16: TX + Optimistic Locking + audit_logs)
```

## Requisitos

- PHP `>= 8.4` con extensión `pdo_pgsql`
- Composer `2.x`
- Docker + Docker Compose (PostgreSQL 16 y Redis 7)

## Puesta en marcha

```bash
composer install
make up
make migrate
```

Levantar la API local conectada a PostgreSQL 16 y Redis 7:

```bash
DATABASE_URL=postgres://ledger:ledger_dev@127.0.0.1:5432/ledger \
REDIS_URL=redis://127.0.0.1:6379/0 \
JWT_SECRET=change-me-in-production \
make serve
```

> **Nota de seguridad (`JWT_SECRET`):** si `JWT_SECRET` no está definida, `JwtService` usa un secreto por defecto pensado **solo para desarrollo local y tests**. En producción configura siempre una clave aleatoria fuerte por variable de entorno.

## Endpoints

| Método y Ruta | Acceso | Respuestas principales | Descripción |
| :--- | :--- | :--- | :--- |
| `GET /health` | Público | `200` | Liveness check (sin dependencia de DB ni Redis) |
| `GET /ready` | Público | `200` / `503` | Readiness check (`postgres` crítico -> `503`; `redis` degradado/deshabilitado mantiene `200`) |
| `GET /accounts/{id}` | Bearer (`user` dueño o `admin`) | `200` / `401` / `403` / `404` | Saldo, versión, moneda y últimos asientos con `X-Cache: HIT \| MISS` (TTL 60s) |
| `POST /transfers` | Bearer (`user` dueño de origen o `admin`) | `201` / `400` / `401` / `403` / `404` / `409` / `422` | Transferencia de doble partida con Optimistic Locking, auditoría en la misma TX e invalidación doble de caché |
| `GET /audit-logs` | Bearer (`admin`) | `200` / `401` / `403` | Últimos 50 eventos inmutables de auditoría |

## Ejemplos rápidos con `curl`

1. Emitir tokens HS256 de prueba (cuentas seed: `Treasury ARS` pertenece a `aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa`, `Operating ARS` a `bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb`):

```bash
USER_TOKEN=$(JWT_SECRET=change-me-in-production php bin/issue-token.php aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa user)
ADMIN_TOKEN=$(JWT_SECRET=change-me-in-production php bin/issue-token.php cccccccc-cccc-4ccc-8ccc-cccccccccccc admin)
```

2. Verificar readiness (`postgres` + `redis`):

```bash
curl -i http://127.0.0.1:8080/ready
```

3. Consultar cuenta propia (1.ª vez `X-Cache: MISS`, 2.ª vez `X-Cache: HIT`):

```bash
curl -i \
  -H "Authorization: Bearer $USER_TOKEN" \
  http://127.0.0.1:8080/accounts/11111111-1111-4111-8111-111111111111
```

4. Bloqueo de IDOR al intentar leer una cuenta ajena (`403 Forbidden`, incluso si está cacheada):

```bash
curl -i \
  -H "Authorization: Bearer $USER_TOKEN" \
  http://127.0.0.1:8080/accounts/22222222-2222-4222-8222-222222222222
```

5. Ejecutar una transferencia (`201 Created` — registra `audit_logs` e invalida caché de ambas cuentas):

```bash
curl -i -X POST http://127.0.0.1:8080/transfers \
  -H "Authorization: Bearer $USER_TOKEN" \
  -H "Content-Type: application/json" \
  -H "X-Request-ID: transfer-demo-1" \
  -d '{
    "from_account_id": "11111111-1111-4111-8111-111111111111",
    "to_account_id": "22222222-2222-4222-8222-222222222222",
    "amount_cents": 15000,
    "expected_from_version": 1,
    "reference": "Invoice #1042"
  }'
```

6. Consultar logs de auditoría como `admin` (`200 OK`; un `user` recibe `403 Forbidden`):

```bash
curl -i \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  http://127.0.0.1:8080/audit-logs
```

## Comandos (`Makefile`)

| Comando | Descripción |
| :--- | :--- |
| `make up` | Levanta PostgreSQL 16 y Redis 7 en segundo plano |
| `make migrate` | Aplica en orden todas las migraciones idempotentes (`migrations/*.sql`) |
| `make serve` | Inicia el servidor PHP embebido en `127.0.0.1:8080` (`HOST` y `PORT` configurables) |
| `make stan` | Ejecuta PHPStan nivel 8 sobre `bin/`, `public/`, `src/` y `tests/` |
| `make test` | Ejecuta PHPUnit 11.5 (unit tests + integración si `DATABASE_URL`/`REDIS_URL` están activas) |
| `make down` | Detiene y elimina los contenedores de Docker Compose |

Suite completa contra PostgreSQL 16 y Redis 7:

```bash
DATABASE_URL=postgres://ledger:ledger_dev@127.0.0.1:5432/ledger \
REDIS_URL=redis://127.0.0.1:6379/0 \
make test
```

## Estructura del proyecto

```text
php-clean-ledger/
├── .github/workflows/
│   └── ci.yml                    # GitHub Actions CI (PHP 8.4 + PG16 + Redis 7)
├── bin/
│   └── issue-token.php           # CLI para emitir JWT HS256 de prueba
├── migrations/
│   ├── 001_init.sql              # accounts, ledger_transactions, ledger_entries + seed
│   └── 002_audit_logs.sql        # audit_logs inmutable + índice (resource_id, created_at DESC)
├── public/
│   └── index.php                 # Front controller mínimo
├── src/
│   ├── Cache/
│   │   ├── CacheInterface.php
│   │   └── RedisCache.php        # Cliente RESP2 nativo con degradación elegante
│   ├── Database/
│   │   ├── PdoFactory.php
│   │   ├── LedgerRepositoryInterface.php
│   │   └── LedgerRepository.php  # TX PDO + Optimistic Locking + audit_logs
│   ├── Domain/
│   │   ├── Currency.php
│   │   ├── Account.php
│   │   ├── LedgerEntry.php
│   │   ├── Transfer.php
│   │   └── Exception/
│   ├── Http/
│   │   ├── Request.php
│   │   ├── Response.php
│   │   ├── Router.php
│   │   ├── Routes.php
│   │   └── Kernel.php
│   ├── Observability/
│   │   ├── LoggerInterface.php
│   │   └── JsonLogger.php
│   └── Security/
│       ├── Role.php
│       ├── AuthContext.php
│       ├── JwtService.php
│       └── Exception/
├── tests/
│   ├── Cache/RedisCacheTest.php
│   ├── Database/LedgerRepositoryTest.php
│   ├── Domain/TransferTest.php
│   ├── Http/{AuthRbacTest,HealthTest}.php
│   ├── Integration/AuditAndCacheIntegrationTest.php
│   └── Security/JwtServiceTest.php
├── docs/DECISIONS.md             # ADR-001 a ADR-005
├── CONTEXT.md                    # Mapa compacto (<60 líneas) para sesiones con IA
├── docker-compose.yml
├── Makefile
├── composer.json
├── phpstan.neon
└── phpunit.xml
```

## Decisiones de arquitectura

Consulta [`docs/DECISIONS.md`](docs/DECISIONS.md) para ver el registro completo de ADRs (`ADR-001` a `ADR-005`).
