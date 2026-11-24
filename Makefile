# Shortcuts for the local development stack (docker-compose.dev.yml).
# The recette and production commands stay in scripts/first-start.sh.

DEV_COMPOSE = docker compose --profile dev -f docker-compose.yml -f docker-compose.override.yml -f docker-compose.dev.yml

.DEFAULT_GOAL := help
.PHONY: help assets dev dev-up dev-watch dev-down dev-restart dev-rebuild dev-logs dev-app-logs dev-shell dev-ps vite

help:
	@echo "make dev          start the stack, then sync code edits (keep it running)"
	@echo "make vite         start the Vite dev server (HMR), in a second terminal"
	@echo "make dev-up       build and start the stack in the background"
	@echo "make dev-watch    sync code edits into the running app container"
	@echo "make dev-down     stop the stack (data volumes are kept)"
	@echo "make dev-restart  restart the app (clears var/cache)"
	@echo "make dev-rebuild  rebuild the image (dependencies, Dockerfile, theme public files)"
	@echo "make dev-logs     follow the container output (nginx, php-fpm)"
	@echo "make dev-app-logs follow the application logs (errors with their reference)"
	@echo "make dev-shell    open a shell in the app container"
	@echo "make dev-ps       show the stack status"
	@echo "make assets       build the front-end into public/ (npm run build)"

dev: dev-up dev-watch

dev-up:
	$(DEV_COMPOSE) up -d --build

# Edits reach the container only while this runs.
dev-watch:
	$(DEV_COMPOSE) watch --no-up

dev-down:
	$(DEV_COMPOSE) down

dev-restart:
	$(DEV_COMPOSE) restart app

dev-rebuild:
	$(DEV_COMPOSE) up -d --build app

dev-logs:
	$(DEV_COMPOSE) logs -f app

# The application logs to files only (var/log), errors to error-*.log.
dev-app-logs:
	$(DEV_COMPOSE) exec app sh -c "tail -n 20 -F var/log/app-*.log var/log/error-*.log"

dev-shell:
	$(DEV_COMPOSE) exec app sh

dev-ps:
	$(DEV_COMPOSE) ps

vite:
	npm run dev

assets:
	npm run build
