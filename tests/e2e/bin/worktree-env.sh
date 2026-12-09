#!/usr/bin/env bash
# Shared by tests/e2e/bin/common.sh and the bin/docker-* worktree scripts so
# every script derives worktree ids and reads and allocates .env values the
# same way.

# Compose project names only allow [a-z0-9_-], so anything that feeds one
# (including a hand-edited WORKTREE_ID from .env) must pass through this.
sanitize_worktree_id() {
	echo "$1" | tr '[:upper:]' '[:lower:]' | sed 's/[^a-z0-9]/_/g'
}

# Usage: env_file_last_value <env-file> <key>
# Last occurrence wins, matching how `source .env` resolves duplicate keys;
# grepping all occurrences would turn a duplicated key into a multiline value.
env_file_last_value() {
	grep "^$2=" "$1" 2>/dev/null | tail -1 | cut -d= -f2-
}

# Prints the value every other worktree's .env holds for key $1. Those files
# are the only record of what a worktree has claimed while its containers are
# stopped, when the port itself looks free.
other_worktree_env_values() {
	local key=$1 current_dir line
	current_dir=$(pwd)
	# Parse `git worktree list --porcelain` (each worktree starts with `worktree <path>`)
	# so paths containing spaces are handled correctly.
	while IFS= read -r line; do
		if [[ $line =~ ^worktree\ (.+)$ ]]; then
			[[ "${BASH_REMATCH[1]}" == "$current_dir" ]] && continue
			env_file_last_value "${BASH_REMATCH[1]}/.env" "$key"
		fi
	done < <(git worktree list --porcelain 2>/dev/null)
}

# An allocation reads every worktree's .env and then writes one, so two runs
# racing each other could pick the same value. Holds a lock in the shared git
# dir until the calling shell (or subshell) exits. A lock that a killed run
# left behind must not block callers for good, hence the timeout.
acquire_worktree_env_lock() {
	WORKTREE_ENV_LOCK_DIR="$(git rev-parse --git-common-dir 2>/dev/null || echo /tmp)/wcstripe-worktree-env.lock"
	for _ in $(seq 1 50); do
		if mkdir "$WORKTREE_ENV_LOCK_DIR" 2>/dev/null; then
			trap 'rmdir "$WORKTREE_ENV_LOCK_DIR" 2>/dev/null' EXIT
			# Ctrl+C ends bash without running the EXIT trap, so exit normally (130 = interrupted).
			trap 'exit 130' INT
			return 0
		fi
		sleep 0.2
	done
	echo "WARNING: could not acquire $WORKTREE_ENV_LOCK_DIR after 10s; continuing without it." >&2
	echo "         If no other worktree:setup or e2e command is starting, remove that directory." >&2
}

# Usage: find_free_port <key> <range-start> <range-end>
# Picks the first port in the range that no other worktree's .env claims under
# <key> and that is not bound on the host. The port is the function's stdout,
# so progress messages go to stderr.
find_free_port() {
	local key=$1 range_start=$2 range_end=$3 port
	local reserved=" $(other_worktree_env_values "$key" | tr '\n' ' ')"
	for port in $(seq "$range_start" "$range_end"); do
		if [[ "$reserved" == *" $port "* ]]; then
			echo "  Port $port reserved by another worktree, skipping..." >&2
			continue
		fi
		if ! lsof -i ":$port" > /dev/null 2>&1; then
			echo "$port"
			return 0
		fi
	done
	return 1
}
