#!/usr/bin/env bash
# Shared by tests/e2e/bin/common.sh and the bin/docker-worktree-* scripts so
# every script derives worktree ids and reads .env values the same way.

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
