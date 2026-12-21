# The service's tasks. `make test` and `make lint` run on their own (compose.dev.yaml); `make up`
# joins personal-hub's running platform (../personal-hub, or PLATFORM_DIR).
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)
PLATFORM_DIR ?= ../personal-hub
# compose.yaml mounts its var/catalog/
export PLATFORM_DIR
COMPOSE := docker compose --env-file .env.docker
DEV := docker compose -f compose.dev.yaml
RUN := $(DEV) run --rm --no-TTY

.PHONY: setup up down logs test lint check dev-down deploy

setup: ## Create .env.docker with the service's database and broker user (in the running platform)
	PLATFORM_DIR=$(PLATFORM_DIR) bin/setup

up: setup ## Build and start the service next to the platform, then compose the gateways' schemas
	$(COMPOSE) up -d --build --wait automations automations-migrate automations-worker
	$(MAKE) -C $(PLATFORM_DIR) compose-schema

down: ## Stop the service (its data stays in the platform's database)
	$(COMPOSE) down

logs:
	$(COMPOSE) logs -f

test: ## Behat and PHPUnit against a PostgreSQL of its own (no platform needed)
	$(DEV) build -q automations-dev
	$(RUN) automations-dev sh -c 'composer install -q --no-progress && vendor/bin/behat --strict --no-interaction && vendor/bin/phpunit'

lint: ## PHPStan and PHPCS
	$(DEV) build -q automations-dev
	$(RUN) --no-deps automations-dev sh -c 'composer install -q --no-progress && vendor/bin/phpstan analyse --no-progress --memory-limit=1G && vendor/bin/phpcs'

check: test lint

dev-down: ## Stop the standalone PostgreSQL
	$(DEV) --profile tools down -v

deploy: ## Deploy the latest main commit to the server once its image is on Docker Hub
	PLATFORM_DIR=$(PLATFORM_DIR) bin/deploy

.PHONY: demo
demo: ## Run a synthetic morning and a dentist reminder without platform credentials or network calls
	$(DEV) build -q automations-dev
	$(RUN) --no-deps automations-dev sh -c 'composer install -q --no-progress && php bin/demo'
