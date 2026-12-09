#!/bin/bash
# bin/docker-port-setup.sh
# Ensures .env exists with WORDPRESS_PORT and WORKTREE_ID.

set -e

ENV_FILE=".env"
PORT_RANGE_START=8170
PORT_RANGE_END=8189
MAIN_CHECKOUT_DEFAULT_PORT=8072
source "$(dirname "${BASH_SOURCE[0]}")/../tests/e2e/bin/worktree-env.sh"

is_main_checkout() {
    if ! git rev-parse --is-inside-work-tree &>/dev/null; then
        return 0
    fi
    local git_dir git_common_dir
    git_dir=$(git rev-parse --git-dir)
    git_common_dir=$(git rev-parse --git-common-dir)
    [[ "$git_dir" == "$git_common_dir" ]]
}

DEFAULT_WORKTREE_ID=$(sanitize_worktree_id "$(basename "$(pwd)")")

acquire_worktree_env_lock

if [[ -f "$ENV_FILE" ]]; then
    source "$ENV_FILE"
fi

if [[ -z "$WORKTREE_ID" ]]; then
    if is_main_checkout; then
        WORKTREE_ID="default"
    else
        WORKTREE_ID="$DEFAULT_WORKTREE_ID"
    fi
    echo "WORKTREE_ID=$WORKTREE_ID" >> "$ENV_FILE"
    echo "Set WORKTREE_ID=$WORKTREE_ID"
fi

if [[ -z "$WORDPRESS_PORT" ]]; then
    if is_main_checkout; then
        WORDPRESS_PORT=$MAIN_CHECKOUT_DEFAULT_PORT
        echo "WORDPRESS_PORT=$WORDPRESS_PORT" >> "$ENV_FILE"
        echo "Set WORDPRESS_PORT=$WORDPRESS_PORT (main checkout default)"
    else
        echo "Scanning for available port in $PORT_RANGE_START-$PORT_RANGE_END..."
        WORDPRESS_PORT=$(find_free_port WORDPRESS_PORT $PORT_RANGE_START $PORT_RANGE_END) || {
            echo "Error: No available ports in range $PORT_RANGE_START-$PORT_RANGE_END"
            exit 1
        }
        echo "WORDPRESS_PORT=$WORDPRESS_PORT" >> "$ENV_FILE"
        echo "Set WORDPRESS_PORT=$WORDPRESS_PORT"
    fi
fi

echo "Using WORKTREE_ID=$WORKTREE_ID, WORDPRESS_PORT=$WORDPRESS_PORT"
