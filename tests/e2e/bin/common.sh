#!/usr/bin/env bash

CWD=$(pwd)
E2E_ROOT="$CWD/tests/e2e"

source "$(dirname "${BASH_SOURCE[0]}")/worktree-env.sh"
source "$(dirname "${BASH_SOURCE[0]}")/e2e-stack-defaults.sh"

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

# Two worktrees on one project would recreate each other's containers.
refuse_shared_e2e_project() {
	if other_worktree_env_values E2E_COMPOSE_PROJECT | grep -qxF "$1"; then
		error "The e2e project $1 is also reserved in another worktree's .env (see 'npm run worktree:status')."
		echo "  If $CWD/.env was copied from another checkout, delete it and run 'npm run worktree:setup'."
		echo "  Otherwise set a unique WORKTREE_ID in it and remove its E2E_* lines."
		exit 1
	fi
}

# Appends this worktree's e2e project and ports to .env. Runs in a subshell so
# the lock's EXIT trap stays separate from the calling script's.
reserve_e2e_stack() (
	acquire_worktree_env_lock

	worktree_id=$(env_file_last_value "$CWD/.env" WORKTREE_ID)
	id_line=
	if [[ -z "$worktree_id" ]]; then
		# Without an id in .env, worktree:cleanup would assume the main checkout's.
		worktree_id=$(sanitize_worktree_id "$(basename "$CWD")")
		id_line="WORKTREE_ID=$worktree_id"$'\n'
	fi
	project="$E2E_DEFAULT_COMPOSE_PROJECT-$(sanitize_worktree_id "$worktree_id")"
	refuse_shared_e2e_project "$project"
	wp_port=$(find_free_port E2E_WP_PORT 8290 8309) && db_port=$(find_free_port E2E_DB_PORT 6800 6819) || {
		error "No free e2e ports in 8290-8309 / 6800-6819. Run 'npm run worktree:status' to see which worktrees hold them."
		exit 1
	}

	# Starts on a new line: a last line without a newline would swallow the first key.
	printf '\n%sE2E_COMPOSE_PROJECT=%s\nE2E_WP_PORT=%s\nE2E_DB_PORT=%s\n' "$id_line" "$project" "$wp_port" "$db_port" >> "$CWD/.env" \
		&& echo "Reserved e2e stack $project (ports $wp_port/$db_port) for this worktree in .env"
)

# Only for runs against the local Docker stack, not remote --base_url runs. A worktree
# reserves its own stack on first use; the main checkout and CI keep the defaults.
use_isolated_e2e_stack() {
	if [[ -z "$E2E_COMPOSE_PROJECT" ]] \
		&& [[ "$(git rev-parse --git-dir 2>/dev/null)" != "$(git rev-parse --git-common-dir 2>/dev/null)" ]]; then
		local reserved
		reserved=$(env_file_last_value "$CWD/.env" E2E_COMPOSE_PROJECT)
		# The default project in a worktree's .env was copied from the main checkout.
		if [[ -z "$reserved" || "$reserved" == "$E2E_DEFAULT_COMPOSE_PROJECT" ]]; then
			reserve_e2e_stack || exit 1
		else
			# A .env copied from another worktree carries that worktree's reservation.
			refuse_shared_e2e_project "$reserved"
		fi
	fi

	# Env var, then .env, then default (one fallback per line). Exported for the compose file.
	export E2E_COMPOSE_PROJECT=${E2E_COMPOSE_PROJECT:-$(env_file_last_value "$CWD/.env" E2E_COMPOSE_PROJECT)}
	export E2E_COMPOSE_PROJECT=${E2E_COMPOSE_PROJECT:-$E2E_DEFAULT_COMPOSE_PROJECT}
	export E2E_WP_PORT=${E2E_WP_PORT:-$(env_file_last_value "$CWD/.env" E2E_WP_PORT)}
	export E2E_WP_PORT=${E2E_WP_PORT:-$E2E_DEFAULT_WP_PORT}
	export E2E_DB_PORT=${E2E_DB_PORT:-$(env_file_last_value "$CWD/.env" E2E_DB_PORT)}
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
