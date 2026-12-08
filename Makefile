.PHONY: serve test stan up down migrate

HOST ?= 127.0.0.1
PORT ?= 8080
POSTGRES_USER ?= ledger
POSTGRES_DB ?= ledger

serve:
	php -S $(HOST):$(PORT) -t public public/index.php

test:
	./vendor/bin/phpunit

stan:
	./vendor/bin/phpstan analyse --memory-limit=256M

up:
	docker compose up -d

down:
	docker compose down

migrate:
	@for f in migrations/*.sql; do \
		echo "Applying $$f..."; \
		docker compose exec -T postgres psql -v ON_ERROR_STOP=1 -U $(POSTGRES_USER) -d $(POSTGRES_DB) < "$$f"; \
	done
