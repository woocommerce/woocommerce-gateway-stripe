#!/usr/bin/env bash

CWD=$(pwd)
E2E_ROOT="$CWD/tests/e2e"

source "$(dirname "${BASH_SOURCE[0]}")/worktree-env.sh"
source "$(dirname "${BASH_SOURCE[0]}")/e2e-stack-defaults.sh"
# Grep rather than source .env so unrelated keys can't leak into the scripts.
env_file_value() {
	env_file_last_value "$CWD/.env" "$1"
}

ADMIN_USER=${ADMIN_USER-admin}
ADMIN_PASSWORD=${ADMIN_PASSWORD-admin}
ADMIN_EMAIL=${ADMIN_EMAIL-admin@example.com}

# --

error() {
	echo
	echo -e "\033[0;31mERROR\033[0m  $1"
}

step() {
	echo
	echo -e "\033[0;34m=>\033[0m $1"
}

check_dep() {
	if ! $1 --version > /dev/null 2>&1; then
		echo
		error "This script needs \033[0;34m$1\033[0m, please install it and try again."
		exit 1
	fi
}

# Claims a compose project and two host ports for this worktree by appending
# them to .env, which is where other worktrees' claims, worktree:status and
# worktree:cleanup look. The ranges are disjoint from the dev-site range in
# bin/docker-port-setup.sh and from the main checkout's e2e defaults.
# Runs in a subshell so the lock's EXIT trap fires when the claim is written
# and cannot replace, or be replaced by, a trap of the calling script.
reserve_e2e_stack() (
	acquire_worktree_env_lock

	worktree_id=$(env_file_value WORKTREE_ID)
	id_line=
	if [[ -z "$worktree_id" ]]; then
		# Recorded with the claim: worktree:cleanup assumes the main checkout's
		# id for a .env that names none, and would drop its test database.
		worktree_id=$(sanitize_worktree_id "$(basename "$CWD")")
		id_line="WORKTREE_ID=$worktree_id"$'\n'
	fi
	project="$E2E_DEFAULT_COMPOSE_PROJECT-$(sanitize_worktree_id "$worktree_id")"
	# Sanitizing maps distinct names (foo-bar, foo.bar) to the same id, and two
	# worktrees sharing a project would force-recreate each other's stack.
	if other_worktree_env_values E2E_COMPOSE_PROJECT | grep -qxF "$project"; then
		error "The e2e project $project is already claimed in another worktree's .env."
		echo "  Its name comes from WORKTREE_ID=$worktree_id in $CWD/.env. If that file was copied"
		echo "  from another checkout, delete it and run 'npm run worktree:setup'; otherwise"
		echo "  set a unique WORKTREE_ID in it."
		exit 1
	fi
	wp_port=$(find_free_port E2E_WP_PORT 8290 8309) && db_port=$(find_free_port E2E_DB_PORT 6800 6819) || {
		error "No free e2e ports in 8290-8309 / 6800-6819. Run 'npm run worktree:status' to see which worktrees hold them."
		exit 1
	}

	printf '%sE2E_COMPOSE_PROJECT=%s\nE2E_WP_PORT=%s\nE2E_DB_PORT=%s\n' "$id_line" "$project" "$wp_port" "$db_port" >> "$CWD/.env"
	echo "Reserved e2e stack $project (ports $wp_port/$db_port) for this worktree in .env"
)

# Docker paths call this before touching a stack; a remote --base_url run
# never touches a local one, so it must not call it. The compose project and
# host ports are machine-global, so a worktree left on the defaults would
# operate on the main checkout's stack. It claims its own on first use instead
# of at worktree:setup, so only worktrees that run e2e hold ports. The main
# checkout (git-dir == git-common-dir), CI and non-git copies keep the defaults.
use_isolated_e2e_stack() {
	if [[ -z "$E2E_COMPOSE_PROJECT" ]] \
		&& [[ "$(git rev-parse --git-dir 2>/dev/null)" != "$(git rev-parse --git-common-dir 2>/dev/null)" ]]; then
		local claimed
		claimed=$(env_file_value E2E_COMPOSE_PROJECT)
		# The default project in a worktree's .env was copied from the main checkout.
		if [[ -z "$claimed" || "$claimed" == "$E2E_DEFAULT_COMPOSE_PROJECT" ]]; then
			reserve_e2e_stack || exit 1
		fi
	fi

	# Resolution: env var > .env key > default (two lines per var: one ${:-}
	# holds one fallback). Exported so docker compose can interpolate them in
	# env/docker-compose.yml.
	export E2E_COMPOSE_PROJECT=${E2E_COMPOSE_PROJECT:-$(env_file_value E2E_COMPOSE_PROJECT)}
	export E2E_COMPOSE_PROJECT=${E2E_COMPOSE_PROJECT:-$E2E_DEFAULT_COMPOSE_PROJECT}
	export E2E_WP_PORT=${E2E_WP_PORT:-$(env_file_value E2E_WP_PORT)}
	export E2E_WP_PORT=${E2E_WP_PORT:-$E2E_DEFAULT_WP_PORT}
	export E2E_DB_PORT=${E2E_DB_PORT:-$(env_file_value E2E_DB_PORT)}
	export E2E_DB_PORT=${E2E_DB_PORT:-$E2E_DEFAULT_DB_PORT}
}

load_e2e_local_env() {
	if [[ -f "$E2E_ROOT/config/local.env" ]]; then
		# Unreplaced <placeholder> values from local.env.example are not valid shell:
		# sourcing one aborts the rest of the file, silently dropping every variable
		# below it. Blank them out so only the values actually filled in take effect.
		eval "$(sed -E 's/=<[^>]*>[[:space:]]*$/=/' "$E2E_ROOT/config/local.env")"
	fi
}

redirect_output() {
	if [[ "$DEBUG" = true ]]; then
        "$@"
    else
        "$@" >> ${E2E_ROOT}/e2e-setup.log 2>&1
    fi
}

validate_stripe_listener_credentials() {
	if [[ -z "$STRIPE_SECRET_KEY" ]]; then
		error "STRIPE_SECRET_KEY must be set in tests/e2e/config/local.env."
		return 1
	fi

	step "Validating Stripe listener credentials"
	# `--print-secret` returns a webhook signing secret on stdout, so only stderr
	# can be persisted safely.
	if ! docker run --rm stripe/stripe-cli listen --api-key="$STRIPE_SECRET_KEY" --print-secret > /dev/null 2>> "$E2E_ROOT/e2e-setup.log"; then
		error "Stripe listener credential validation failed."
		echo "  See tests/e2e/e2e-setup.log for details. OAuth keys are not supported by Stripe CLI listeners."
		return 1
	fi
}

# --user xfs forces the wordpress:cli container to use a user with the same ID as the main wordpress container.
# See: https://hub.docker.com/_/wordpress#running-as-an-arbitrary-user
cli() {
	docker run -i --rm --user 33:33 --env-file "${E2E_ROOT}/env/default.env" --env WP_CLI_CONFIG_PATH=/var/www/html/wp-content/plugins/woocommerce-gateway-stripe/tests/e2e/env/wp-cli.yml --volumes-from "${E2E_COMPOSE_PROJECT}-wordpress" --network container:"${E2E_COMPOSE_PROJECT}-wordpress" wordpress:cli "$@"
}
