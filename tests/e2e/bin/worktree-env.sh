#!/usr/bin/env bash
# Shared by tests/e2e/bin/common.sh and the bin/docker-* worktree scripts.

# Compose project names only allow [a-z0-9_-], so anything that feeds one
# (including a hand-edited WORKTREE_ID from .env) must pass through this.
sanitize_worktree_id() {
	echo "$1" | tr '[:upper:]' '[:lower:]' | sed 's/[^a-z0-9]/_/g'
}

# Usage: env_file_last_value <env-file> <key>
# Prints the key's value, or nothing if absent. The last occurrence wins, as with `source`.
env_file_last_value() {
	grep "^$2=" "$1" 2>/dev/null | tail -1 | cut -d= -f2-
}

# Prints key $1's value from every other worktree's .env: the only record of
# what a worktree holds while its containers are stopped.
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

# Lets one run choose ports at a time. The lock is a directory, because `mkdir`
# fails when it exists. A leftover one is skipped after 10s (50 tries, 0.2s apart).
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
# Prints the first port that no other worktree's .env holds under <key> and nothing listens on.
find_free_port() {
	local key=$1 range_start=$2 range_end=$3 port reserved
	reserved=$(other_worktree_env_values "$key")
	for port in $(seq "$range_start" "$range_end"); do
		if grep -qx "$port" <<< "$reserved"; then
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
