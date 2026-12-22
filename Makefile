# automations' tasks. They need only Docker.
export HOST_UID := $(shell id -u)
export HOST_GID := $(shell id -g)
DEV := docker compose -f compose.dev.yaml
RUN := $(DEV) run --rm --no-TTY

.PHONY: test lint check dev-down

test: ## Behat and PHPUnit against a PostgreSQL of its own (no platform needed)
	$(DEV) build -q automations-dev
	$(RUN) automations-dev sh -c 'composer install -q --no-progress && vendor/bin/behat --strict --no-interaction && vendor/bin/phpunit'

lint: ## PHPStan and PHPCS
	$(DEV) build -q automations-dev
	$(RUN) --no-deps automations-dev sh -c 'composer install -q --no-progress && vendor/bin/phpstan analyse --no-progress --memory-limit=1G && vendor/bin/phpcs'

check: test lint

dev-down: ## Stop the standalone PostgreSQL
	$(DEV) --profile tools down -v

.PHONY: demo
demo: ## Run a synthetic morning and a dentist reminder without platform credentials or network calls
	$(DEV) build -q automations-dev
	$(RUN) --no-deps automations-dev sh -c 'composer install -q --no-progress && php bin/demo'
