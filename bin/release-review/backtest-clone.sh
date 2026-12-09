#!/usr/bin/env bash
# Builds a copy of the repository as it stood at a past release, for backtests.

set -euo pipefail

if [[ $# -ne 3 ]]; then
	echo "Usage: backtest-clone.sh <release tag> <base tag> <dest>" >&2
	exit 1
fi

RELEASE="$1"
BASE="$2"
DEST="$3"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
GROUND_TRUTH="$ROOT/.claude/skills/release-review/backtest/ground-truth.json"

if [[ -e "$DEST" ]]; then
	echo "Refusing to overwrite $DEST" >&2
	exit 1
fi

# Fetching the two tags by refspec brings only commits reachable from them, so
# the fixes that came later do not exist in the clone at all. No remote is
# configured, which leaves nothing to fetch them from afterwards.
git init --quiet "$DEST"
git -C "$DEST" fetch --quiet --no-tags "$ROOT" \
	"refs/tags/$RELEASE:refs/tags/$RELEASE" \
	"refs/tags/$BASE:refs/tags/$BASE"
git -C "$DEST" checkout --quiet --detach "$RELEASE"

leaked=0
while read -r commit; do
	if git -C "$DEST" cat-file -e "$commit^{commit}" 2>/dev/null; then
		echo "Leak: fix commit $commit is present in the clone" >&2
		leaked=1
	fi
done < <(node -e "
const g = require('$GROUND_TRUTH');
for (const e of g.escapes) if (e.release === '$RELEASE') console.log(e.fix_commit);
")
if [[ "$leaked" -ne 0 ]]; then
	exit 1
fi

# The tools are copied in rather than checked out because they did not exist
# at the release. The backtest directory holds the answers and stays behind.
mkdir -p "$DEST/.claude/skills" "$DEST/.claude/workflows" "$DEST/bin"
cp -R "$ROOT/.claude/skills/release-review" "$DEST/.claude/skills/release-review"
rm -rf "$DEST/.claude/skills/release-review/backtest"
cp "$ROOT/.claude/workflows/release-review.js" "$DEST/.claude/workflows/release-review.js"
cp -R "$ROOT/bin/release-review" "$DEST/bin/release-review"
cp "$ROOT/bin/docker-worktree-cleanup.sh" "$DEST/bin/docker-worktree-cleanup.sh"

echo "$DEST"
