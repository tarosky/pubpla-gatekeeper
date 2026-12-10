#!/bin/bash
# Start or stop Mailpit next to wp-env (#28).
#
#   scripts/mailpit.sh start   # after wp-env start
#   scripts/mailpit.sh stop    # before wp-env stop / destroy
#
# The container belongs to the compose project "pubpla-gatekeeper-mailpit", so `stop` removes only it.
# Ports can be changed with MAILPIT_UI_PORT (default 8025) and MAILPIT_SMTP_PORT (default 1025).
set -e

cd "$(dirname "$0")/.."
PROJECT=pubpla-gatekeeper-mailpit
COMPOSE_FILE=scripts/mailpit.compose.yaml

case "$1" in
	start)
		INSTALL_PATH=$(npx wp-env install-path 2>/dev/null | tail -1)
		if [ -z "$INSTALL_PATH" ]; then
			echo "Mailpit: wp-env is not set up. Run npm run start first." >&2
			exit 1
		fi
		export WP_ENV_NETWORK="$(basename "$INSTALL_PATH")_default"
		if ! docker network inspect "$WP_ENV_NETWORK" >/dev/null 2>&1; then
			echo "Mailpit: Docker network $WP_ENV_NETWORK not found. Is wp-env running?" >&2
			exit 1
		fi
		docker compose -p "$PROJECT" -f "$COMPOSE_FILE" up -d
		echo "Mailpit: http://localhost:${MAILPIT_UI_PORT:-8025}"
		;;
	stop)
		# The network name is not needed to remove the container.
		WP_ENV_NETWORK=unused docker compose -p "$PROJECT" -f "$COMPOSE_FILE" down
		;;
	*)
		echo "Usage: $0 start|stop" >&2
		exit 1
		;;
esac
