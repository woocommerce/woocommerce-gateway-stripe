#!/usr/bin/env bash
# Manages the worktrees ("lanes") that release-review verifiers run tests in.

set -euo pipefail

PLUGIN_DIR=/var/www/html/wp-content/plugins/woocommerce-gateway-stripe
LANES_DIR_NAME=.wcstripe-release-review

usage() {
	echo "Usage: lane.sh sweep <repo>" >&2
	echo "       lane.sh create <repo> <sha> <n>" >&2
	echo "       lane.sh reset <lane> <sha>" >&2
	echo "       lane.sh canary <lane>" >&2
	echo "       lane.sh jest <lane> [jest args]" >&2
	echo "       lane.sh npm <lane> [npm args]" >&2
	echo "       lane.sh phpunit <lane> [phpunit args]" >&2
	echo "       lane.sh destroy <repo> <lane>" >&2
	exit 1
}

lanes_root() {
	echo "$(cd "$1/.." && pwd)/$LANES_DIR_NAME"
}

# reset and destroy discard work and delete files, so every subcommand that
# takes a lane refuses a path that is not one. A wrong argument must never
# reach the main checkout.
require_lane() {
	local lane="$1"
	if [[ "$(basename "$lane")" != rr-lane-* || "$(basename "$(dirname "$lane")")" != "$LANES_DIR_NAME" ]]; then
		echo "lane.sh: not a lane: $lane" >&2
		exit 1
	fi
}

# The id names the lane's container, image tag and test database.
lane_id() {
	local id=""
	if [[ -f "$1/.env" ]]; then
		id="$(grep '^WORKTREE_ID=' "$1/.env" | head -1 | cut -d= -f2 || true)"
	fi
	# Without .env (before port setup, or after a partial cleanup), apply the
	# rule port setup uses to derive the id from the directory name.
	[[ -n "$id" ]] || id="$(basename "$1" | tr - _)"
	echo "$id"
}

# Kept in the worktree's git directory because that survives `reset`, is
# removed with the worktree, and needs no quoting when the path has spaces.
node_dir_file() {
	echo "$(git -C "$1" rev-parse --absolute-git-dir)/rr-node-dir"
}

# Dependency sets a lane is not using at the moment. They live outside the
# lane so that checkout and `git clean` cannot touch them, under a name the
# rr-lane-* glob in sweep does not match.
deps_store() {
	echo "$(dirname "$1")/deps/$(basename "$1")"
}

# A release can change its test tooling, and the older release's test
# configuration then fails to load against the newer packages. A control at
# the base release therefore needs the dependencies that release locked. Each
# set is installed once, the first time the lane is at a commit with that
# lockfile, and swapped by rename afterwards.
sync_deps() {
	local lane="$1" dir="$2" lockfile="$3"
	shift 3
	local store wanted active=""
	store="$(deps_store "$lane")"
	wanted="$(git -C "$lane" hash-object "$lockfile" 2>/dev/null || echo none)"
	if [[ -f "$store/$dir.active" ]]; then
		active="$(cat "$store/$dir.active")"
	fi
	# The directory check covers a reset that was interrupted after the set was
	# moved out and before the marker was cleared.
	if [[ "$active" == "$wanted" && -d "$lane/$dir" ]]; then
		return 0
	fi

	mkdir -p "$store"
	if [[ -d "$lane/$dir" ]]; then
		if [[ -n "$active" ]]; then
			rm -rf "$store/$dir.$active"
			mv "$lane/$dir" "$store/$dir.$active"
		else
			# No record of which lockfile this set belongs to, which is what an
			# interrupted install leaves behind.
			rm -rf "${lane:?}/$dir"
		fi
	fi
	# Cleared before installing so that a failed install is not taken for a
	# complete set on the next reset.
	: > "$store/$dir.active"
	if [[ -d "$store/$dir.$wanted" ]]; then
		mv "$store/$dir.$wanted" "$lane/$dir"
	else
		"$@" >&2
	fi
	echo "$wanted" > "$store/$dir.active"
}

# Records the lockfile the installed set belongs to, without installing.
mark_deps() {
	local lane="$1" dir="$2" lockfile="$3"
	mkdir -p "$(deps_store "$lane")"
	git -C "$lane" hash-object "$lockfile" > "$(deps_store "$lane")/$dir.active"
}

install_composer_deps() {
	( cd "$1" && composer install --no-interaction )
}

# Works from the id alone, so it can also clear up after a lane whose
# directory is gone or that belongs to another clone. It does not go through
# the lane's own npm scripts, which may be missing at an older commit.
remove_docker_state() {
	local id="$1"
	[[ "$id" == rr_lane_* ]] || return 0
	docker rm -f "wcstripe_wp_$id" >/dev/null 2>&1 || true
	docker exec wcstripe_db mariadb -uroot -pwordpress \
		-e "DROP DATABASE IF EXISTS \`wcstripe_tests_$id\`;" >/dev/null 2>&1 || true
	# Only the lane's tag goes; the image it was tagged from stays.
	docker rmi "wcstripe_wp_$id" >/dev/null 2>&1 || true
	# The lane's compose project is named after its directory, and its volumes
	# outlive the container.
	local volumes
	volumes="$(docker volume ls -q | grep "^${id//_/-}_" || true)"
	if [[ -n "$volumes" ]]; then
		# shellcheck disable=SC2086
		docker volume rm $volumes >/dev/null 2>&1 || true
	fi
}

cmd_create() {
	local repo="$1" sha="$2" n="$3"
	local lane
	lane="$(lanes_root "$repo")/rr-lane-$n"
	mkdir -p "$(dirname "$lane")"

	# A create that failed part-way, or a lane from another clone, may still
	# be at this path.
	if [[ -e "$lane" ]]; then
		cmd_destroy "$repo" "$lane"
	fi

	# Hooks are skipped because the repository's post-checkout hook expects
	# installed dependencies. --force allows the path to be reused when an
	# earlier lane directory was deleted by hand and is still registered.
	# Everything except the final path goes to stderr so callers can capture
	# the lane path from stdout.
	git -C "$repo" -c core.hooksPath=/dev/null worktree add --force --detach "$lane" "$sha" >&2

	# Provisioning runs in a child process so that a failure at any step comes
	# back as an exit status (errexit does not apply inside `if`), and a
	# half-built lane is removed instead of being left holding a port.
	if ! bash "${BASH_SOURCE[0]}" provision "$lane" >&2; then
		cmd_destroy "$repo" "$lane"
		return 1
	fi
	echo "$lane"
}

cmd_provision() {
	local lane="$1"
	require_lane "$lane"
	cd "$lane"

	# Native modules are built for the node that runs `npm ci`, so a lane has
	# to be installed with the node version the repo pins. Checking before the
	# install avoids paying for a dependency install that cannot work. A minor
	# version below the range in package.json is left for `npm ci` to reject.
	if [[ -f .nvmrc ]]; then
		local required actual
		required="$(tr -d 'v \n' < .nvmrc | cut -d. -f1)"
		actual="$(node -p 'process.versions.node.split(".")[0]')"
		if [[ "$actual" != "$required" ]]; then
			echo "lane.sh: node $required.x is required (.nvmrc), but node $actual is on PATH. Put a node $required binary on PATH and retry." >&2
			exit 1
		fi
	fi

	composer install --no-interaction
	npm ci
	mark_deps "$lane" vendor composer.lock
	mark_deps "$lane" node_modules package-lock.json
	./bin/docker-port-setup.sh
	./bin/docker-preflight.sh

	# A fresh image build is slow and depends on package mirrors being
	# reachable, so lanes reuse an image that is already built.
	local id base_image="${RR_BASE_IMAGE:-wcstripe_wp_default}"
	id="$(lane_id "$lane")"
	if docker image inspect "$base_image" >/dev/null 2>&1; then
		docker tag "$base_image" "wcstripe_wp_$id"
		docker compose up --no-build --force-recreate -d
	else
		docker compose up --build --force-recreate -d
	fi
	./bin/docker-setup.sh

	# Jest runs from shells whose default node may differ from the one that
	# installed node_modules (for example another CPU architecture), so the
	# lane records which node to use. execPath is the real install location;
	# the directory a version manager puts on PATH can be gone by then.
	dirname "$(node -p 'process.execPath')" > "$(node_dir_file "$lane")"
}

cmd_reset() {
	local lane="$1" sha="$2"
	require_lane "$lane"
	# The name check alone would let a plain directory with a lane's name pass,
	# and git would then act on whichever repository encloses it.
	if [[ ! "$(git -C "$lane" rev-parse --show-toplevel 2>/dev/null)" -ef "$lane" ]]; then
		echo "lane.sh: not a worktree: $lane" >&2
		exit 1
	fi
	# reset --hard also drops intent-to-add entries left by `git add -N`, which
	# checkout --force would otherwise carry over.
	git -C "$lane" reset --hard >&2
	# The repository's post-checkout hook reinstalls npm dependencies with
	# whichever node is on PATH, which can differ from the one the lane was
	# installed with, so hooks are skipped.
	git -C "$lane" -c core.hooksPath=/dev/null checkout --detach --force "$sha" >&2
	# -d without -x keeps ignored files: .env, node_modules and vendor.
	git -C "$lane" clean -fd >&2
	sync_deps "$lane" vendor composer.lock install_composer_deps "$lane"
	sync_deps "$lane" node_modules package-lock.json with_lane_node "$lane" npm ci
	# Classes load through a Composer classmap, which has to match the files
	# at the commit just checked out. The skipped hook would have rebuilt it.
	( cd "$lane" && composer dump-autoload >&2 )
}

# Runs one existing test of each kind at whatever commit the lane is on. Used
# at the base release before a run, so that the report can say when a control
# there was never possible instead of each verifier finding out separately.
cmd_canary() {
	local lane="$1"
	require_lane "$lane"
	local jest=false phpunit=false test
	# sed reads the whole listing. `head -1` would close the pipe early, and
	# under pipefail a long listing then fails the assignment.
	test="$(git -C "$lane" ls-files 'client/*.test.js' | sed -n 1p)"
	if [[ -n "$test" ]] && cmd_jest "$lane" "$test" >&2; then
		jest=true
	fi
	# PHPUnit is given a class filter, not a file: it loads a file argument only
	# when the class is named after the file, which these tests are not. A
	# filter that matches nothing still exits 0, hence the check for a line
	# that starts with "OK" ("OK (6 tests..." or "OK, but ... skipped ...").
	local class output=""
	test="$(git -C "$lane" ls-files 'tests/phpunit/*-test.php' | sed -n 1p)"
	class="$(grep -m1 -oE '^class [A-Za-z0-9_]+' "$lane/$test" 2>/dev/null | cut -d' ' -f2 || true)"
	if [[ -n "$class" ]] && output="$(cmd_phpunit "$lane" --filter "^$class::" 2>&1)" && grep -q '^OK' <<<"$output"; then
		phpunit=true
	fi
	echo "$output" >&2
	echo "{ \"jest\": $jest, \"phpunit\": $phpunit }"
}

# Node tooling in a lane has to run with the node that installed the lane's
# node_modules, not whichever one the calling shell has.
with_lane_node() {
	local lane="$1"
	shift
	local node_dir=""
	if [[ -f "$(node_dir_file "$lane")" ]]; then
		node_dir="$(cat "$(node_dir_file "$lane")")"
	fi
	( cd "$lane" && PATH="${node_dir:+$node_dir:}$PATH" "$@" )
}

cmd_jest() {
	local lane="$1"
	shift
	require_lane "$lane"
	with_lane_node "$lane" npx wp-scripts test-unit-js --config tests/js/jest.config.js "$@"
}

cmd_npm() {
	local lane="$1"
	shift
	require_lane "$lane"
	with_lane_node "$lane" npm "$@"
}

cmd_phpunit() {
	local lane="$1"
	shift
	require_lane "$lane"
	local id
	id="$(lane_id "$lane")"
	# Uses the container name rather than `npm run test:php` because the lane
	# may be checked out at the base release, whose scripts can differ.
	docker exec -u www-data "wcstripe_wp_$id" \
		"$PLUGIN_DIR/bin/install-wp-tests.sh" "wcstripe_tests_$id" >&2
	docker exec -u www-data -e XDEBUG_MODE=off "wcstripe_wp_$id" \
		"$PLUGIN_DIR/vendor/bin/phpunit" \
		--configuration "$PLUGIN_DIR/phpunit.xml.dist" "$@"
}

cmd_destroy() {
	local repo="$1" lane="$2"
	require_lane "$lane"
	remove_docker_state "$(lane_id "$lane")"
	git -C "$repo" worktree remove --force "$lane" >&2 || true
	# A lane left by a run against a different clone is not in this repo's
	# worktree list, so the removal above does nothing and the directory would
	# block the next `worktree add` at the same path.
	rm -rf "$lane" "$(deps_store "$lane")"
}

cmd_sweep() {
	local repo="$1"
	local root
	root="$(lanes_root "$repo")"
	if [[ -d "$root" ]]; then
		for lane in "$root"/rr-lane-*; do
			if [[ -d "$lane" ]]; then
				cmd_destroy "$repo" "$lane"
			fi
		done
		# Dependency sets of lanes whose directories are already gone.
		rm -rf "$root/deps"
	fi
	# A run whose lane directories are already gone can still have containers,
	# and their names would collide with this run's.
	local name
	for name in $(docker ps -a --filter 'name=wcstripe_wp_rr_lane_' --format '{{.Names}}'); do
		remove_docker_state "${name#wcstripe_wp_}"
	done
}

[[ $# -ge 2 ]] || usage
command="$1"
shift
case "$command" in
	sweep) cmd_sweep "$@" ;;
	create) [[ $# -eq 3 ]] || usage; cmd_create "$@" ;;
	# Internal: the part of create that runs in a child process.
	provision) cmd_provision "$@" ;;
	reset) [[ $# -eq 2 ]] || usage; cmd_reset "$@" ;;
	canary) [[ $# -eq 1 ]] || usage; cmd_canary "$@" ;;
	jest) cmd_jest "$@" ;;
	npm) cmd_npm "$@" ;;
	phpunit) cmd_phpunit "$@" ;;
	destroy) [[ $# -eq 2 ]] || usage; cmd_destroy "$@" ;;
	*) usage ;;
esac
