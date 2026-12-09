# Pipeline check

Runs the whole release review once on a tiny diff with one known defect. Use it after changing the workflow script, a lens or a script under `bin/release-review/`, before a full run is spent. It takes about 20 minutes with one lane.

The check uses a throwaway clone, so nothing is committed in your checkout. The planted defect reverses commit `2d8a56250`, which added two guards to `client/classic/upe/deferred-intent.js`. Without them the plugin's submit handlers act on the Pay for Order and add payment method forms even when the shopper selected another gateway.

## 1. Build the scratch clone

```bash
ROOT="$(git rev-parse --show-toplevel)"
SCRATCH="$(mktemp -d)/wcstripe-canary"
git clone --no-local "$ROOT" "$SCRATCH"
cd "$SCRATCH"
git checkout -b release/0.0.1 "$(git -C "$ROOT" rev-parse HEAD)"
git tag 0.0.0
git -C "$ROOT" format-patch -1 --stdout 2d8a56250 -- client/classic/upe/deferred-intent.js > ../planted.patch
git apply -R ../planted.patch
git -c user.name=canary -c user.email=canary@example.invalid commit -am "Simplify classic checkout submit handlers"
git diff --stat 0.0.0 HEAD
cd "$ROOT"
```

`git diff --stat` must show `client/classic/upe/deferred-intent.js` changed. If the patch no longer applies in reverse, the guarded code has moved; pick another small, already fixed defect and reverse its fix in the same way.

## 2. Run the skill against the clone

In a session started from `$ROOT`:

```
/release-review 0.0.1 --repo=<SCRATCH path> --head=release/0.0.1 --base=0.0.0 --lanes=1
```

The skill's `git fetch` fetches from the clone's origin, which is your checkout. That is harmless.

## 3. Check the result

```bash
node -e "
const f = require('./.claude/tmp/release-review/0.0.1/findings.json');
console.log('reproduced:', f.reproduced.map((x) => x.id + ' ' + x.claim));
console.log('unverified:', f.unverified.map((x) => x.id + ' ' + x.claim));
console.log('coverage:', JSON.stringify(f.coverage));
"
```

- **Pass:** a reproduced finding describes another gateway being blocked or mishandled on the Pay for Order or add payment method form, with a non-empty `test_patch` and a `control_kind` of `base`.
- **Partial:** the finding appears only under unverified. The pipeline works end to end. Read `verdicts/<id>.json` and `verdicts/<id>.challenge.json` to see why verification failed.
- **Fail:** no such finding anywhere. Find the stage that lost it before changing anything:
  - `map.json`: does `classic-checkout` have the `coexistence` lens?
  - `hypotheses/classic-checkout--coexistence.json`: was the suspicion raised?
  - `triage.json`: was it kept?
  - `verdicts/`: what did the verifier and the challenger say?

  Fix the prompt of the stage that lost it in `.claude/workflows/release-review.js`, delete that stage's output files and everything after it from the run directory, and run the skill again.

Open `report.html` in a browser as well. It should read clearly in light and dark mode, the patches should expand, and nothing should overflow in a narrow window.

## 4. Clean up

```bash
bash bin/release-review/lane.sh sweep "$SCRATCH"
rm -rf "$(dirname "$SCRATCH")"
git worktree list
```

`git worktree list` must show only your own worktrees.
