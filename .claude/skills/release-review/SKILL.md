---
name: release-review
description: Use when a release branch has been cut and needs a release-level defect review before it ships. Triggers include "/release-review 11.3.0", "review the release branch", "release review", "pre-release review". Runs a long multi-agent workflow that reproduces critical and high severity defects with tests and writes a private HTML report. Not for reviewing a single pull request.
---

# Release Review — WC Stripe Gateway

Reviews the whole diff of a release, reproduces each critical or high severity suspicion with a test, and writes a self-contained HTML report. A full run takes hours and many agents; it is meant to be started after the release branch is cut and left to run.

The run has five stages. Map splits the diff into areas. Reviewers read each area through one lens (the files in `lenses/`) and raise suspicions. Triage merges duplicates and keeps the critical and high severity ones. Verifiers write a test for each kept suspicion in a lane, a worktree with its own WordPress container, and a challenger tries to refute each reproduction. The report lists only what was reproduced, plus at most three suspicions that could not be tested.

## Critical rules

- **Never commit, push or modify the release branch or the main checkout.** All test work happens in lane worktrees that this skill creates and removes.
- **Never post the report or any finding anywhere.** This repository is public. The report stays in the run directory; the person who ran the skill decides what to share.
- **Use Stripe test-mode keys only.**
- **Be robust against interruptions or abrupt session closure.** Ensure that basic context and progress is stored in local artifacts or files that make it easy for a review session to be resumed after session closure. The goal is to make sure that session resumption should not lose more than 5 or 10 minutes of work.
- **Keeping the session alive is the user's job.** You cannot keep the machine awake yourself. Before the run starts, remind the user to keep it awake (for example `caffeinate -dims` on macOS or `systemd-inhibit` on Linux) or to run the skill in a cloud session.

## Arguments

`/release-review <version> [--base=<ref>] [--head=<ref>] [--repo=<path>] [--lanes=<1-4>] [--mode=backtest]`

- `version`: required, for example `11.3.0`.
- `--head`: defaults to `origin/release/<version>`.
- `--base`: defaults to the newest earlier release tag that is an ancestor of the head.
- `--repo`: defaults to the current checkout.
- `--lanes`: defaults to 4. Must be between 1 and 4.
- `--mode=backtest`: forbids network lookups, for reviewing a past release without seeing its later fixes.

The steps below use these names. Shell variables do not survive from one command to the next, so set them again at the start of each command or substitute their values.

```bash
ROOT="$(git rev-parse --show-toplevel)"     # the checkout this skill runs from
REPO="<the --repo value, or $ROOT>"         # the repository under review
RUN="$ROOT/.claude/tmp/release-review/<version>"
TOOLS="$ROOT/bin/release-review"
```

## Step 1: Preconditions

Stop with a clear message if any of these fail:

```bash
git -C "$REPO" fetch origin --tags          # skip in backtest mode
git -C "$REPO" rev-parse --verify "<head>^{commit}"
docker info > /dev/null
docker exec wcstripe_db mariadb -uroot -pwordpress -e 'SELECT 1' > /dev/null
node --version
git -C "$REPO" show "<head>:.nvmrc"
git -C "$REPO" show "<head>:package.json"   # the engines field
```

- If the database check fails, the shared development infrastructure is not usable. Tell the user to run `npm run infra:up` from the main checkout; do not start or restart it yourself.
- `node --version` must satisfy the head's `.nvmrc` (same major version) and the `engines` range in the head's `package.json`. Read both from the head, not from the checkout: lanes install the head's dependencies, and a release branch can pin a different node than the branch this skill runs from. If the default `node` does not satisfy them, look for one that does under the user's version manager (`fnm`, `nvm`) and put its directory first on `PATH` for the `lane.sh create` calls in Step 4. Stop if there is none. Only `create` needs this: a lane remembers the node it was installed with.
- Only one release review can run on a machine at a time, because every run uses the same lane directories and container names. Run `docker ps -a --filter 'name=wcstripe_wp_rr_lane_' --format '{{.Names}}'`. If it lists anything, ask the user to confirm that no other release review is running before you go on: Step 4 removes those containers and their worktrees.

Then check for a built development image. Do not stop if it is missing:

```bash
docker image inspect "${RR_BASE_IMAGE:-wcstripe_wp_default}" > /dev/null
```

If this fails, `lane.sh create` builds the image for each lane, which is slower and needs the package mirrors to be reachable. Tell the user, and suggest running `npm run up` once in the main checkout, or setting `RR_BASE_IMAGE` to an image that exists, before the next run.

## Step 2: Start or resume the run

```bash
HEAD_SHA="$(git -C "$REPO" rev-parse "<head>^{commit}")"
```

- If `$RUN/run.json` exists with the same `head_sha` and the same `mode`, this is a resume. Say so and keep the directory. Lanes are removed at the end of every run, so Steps 4 and 5 build them again.
- If it exists with a different `head_sha` or `mode`, the earlier results do not apply. The same holds when the user passed `--base` and it resolves to a commit other than `base_sha` in `$RUN/map-base.json`. Rename the directory to `$RUN.stale-<first 9 characters of the old head sha>`, tell the user why the earlier results are stale, and start fresh.
- Otherwise create `$RUN` with `hypotheses/`, `verdicts/` and `patches/` inside it, and write `run.json` as `{ "head_sha": "<sha>", "mode": "<release|backtest>" }`.

## Step 3: Map the release

Skip if `$RUN/map-base.json` exists.

```bash
node "$TOOLS/map.js" --repo="$REPO" --version=<version> --head=<head> --out="$RUN/map-base.json"
```

Add `--base=<ref>` if the user passed one. Tell the user the base that was chosen and the number of commits and areas. If there are no areas, stop: there is nothing to review.

## Step 4: Create the lanes

```bash
bash "$TOOLS/lane.sh" sweep "$REPO"
bash "$TOOLS/lane.sh" create "$REPO" "$HEAD_SHA" 1
```

`create` prints the lane's absolute path as the only line on stdout. Repeat it for lanes 2 to N, where N is `--lanes`, one at a time: port assignment is not safe in parallel. Each takes about a minute. A `create` that fails removes what it built. If a lane fails to build, continue with the lanes that did; stop only if none did.

Keep the path of every lane that was built. The first of them is the browser lane, `$BROWSER_LANE` below.

Then take every lane to the base release and back, one lane at a time:

```bash
BASE_SHA="$(node -p "require('$RUN/map-base.json').base_sha")"
bash "$TOOLS/lane.sh" reset "<lane>" "$BASE_SHA"
bash "$TOOLS/lane.sh" canary "<lane>"          # first lane only
bash "$TOOLS/lane.sh" reset "<lane>" "$HEAD_SHA"
```

The first `reset` to the base release installs that release's dependencies when its lockfiles differ from the head's, which can take a few minutes; doing it here keeps that wait out of the verifiers. If a `reset` fails, remove that lane with `lane.sh destroy "$REPO" "<lane>"` and continue with the others. If it was the first lane, the next lane that is left becomes `$BROWSER_LANE` and runs `canary`.

`canary` runs one existing Jest test and one existing PHPUnit test at the base release and prints one line such as `{ "jest": true, "phpunit": true }`. Keep that line for Step 5. A `false` means no test of that kind can pass at the base release in this run, so findings of that kind can only be confirmed against a fix. Tell the user, and continue.

## Step 5: Set up the browser rung

This step always ends by writing `$RUN/rungs.json`:

```json
{ "browser": true, "lane": "<$BROWSER_LANE>", "base_control": { "jest": true, "phpunit": true } }
```

`base_control` is the line `canary` printed in Step 4. Leave `lane` out when `browser` is `false`.

The browser rung is off (`"browser": false`) in each of these cases:

- `$ROOT/tests/e2e/config/local.env` is missing. The rung needs it for the Stripe test keys.
- That file holds a live key: `grep -Eq '(sk|pk|rk)_live_' "$ROOT/tests/e2e/config/local.env"` succeeds. Tell the user, and do not copy the file anywhere.
- The user does not let this run take over the local E2E stack. The stack is shared by the whole machine: setting it up for the browser lane replaces one that is already there, and Step 8 stops it. Run `docker ps -a --filter 'name=wcstripe-e2e' --format '{{.Names}}'`. If it lists anything, ask the user whether this run may take the stack over.
- The setup below fails.

Otherwise:

```bash
cp "$ROOT/tests/e2e/config/local.env" "$BROWSER_LANE/tests/e2e/config/local.env"
bash "$TOOLS/lane.sh" npm "$BROWSER_LANE" run build:webpack && bash "$TOOLS/lane.sh" npm "$BROWSER_LANE" run test:e2e-setup
```

A failure here is not fatal; the run continues without the browser rung and the report says so. If the setup command started and then failed, stop what it left running before going on, because those containers are bound to the lane directory and include a Stripe listener:

```bash
bash "$TOOLS/lane.sh" npm "$BROWSER_LANE" run test:e2e-down || true
```

## Step 6: Run the workflow

Build the workflow's arguments from the run directory. This also reads back earlier results, so that a resumed run skips finished work:

```bash
node "$TOOLS/workflow-args.js" --run-dir="$RUN" --repo="$REPO" --skill-dir="$ROOT/.claude/skills/release-review" --lanes="<lane paths, comma separated>" --browser-lane="$BROWSER_LANE"
```

Leave out `--browser-lane` when `rungs.json` says `"browser": false`.

If the command stops because the run directory has verdicts but no readable `triage.json`, the earlier results cannot be matched to suspicions. Rename the run directory to `$RUN.stale-<first 9 characters of the head sha>`, tell the user, and start again from Step 2.

Call the Workflow tool with `scriptPath` set to `$ROOT/.claude/workflows/release-review.js` and `args` set to the object that command printed, unchanged and as real JSON, not as a string. If the Workflow tool is not available in this session, stop and tell the user; do not try to run the stages by hand.

Wait for the workflow to finish. It returns the number of suspicions raised, kept and verified. If it fails partway, go to step 7 anyway: the report states what did not run.

The workflow cannot check that its agents wrote their result files. If it returned `kept` greater than zero and `$RUN/triage.json` is missing, or the number of entries in that file's `kept` list (counting at most 20, the verifier cap) is different, stop and tell the user: the verdicts on disk cannot be trusted to match the suspicions. Do the same if `$RUN/map.json` is missing after a run that got past the Map stage.

## Step 7: Write the report

```bash
node "$TOOLS/assemble-findings.js" --run-dir="$RUN"
node "$TOOLS/render-report.js" --run-dir="$RUN"
```

## Step 8: Clean up

```bash
bash "$TOOLS/lane.sh" npm "<lane from rungs.json>" run test:e2e-down || true     # only if rungs.json says "browser": true
bash "$TOOLS/lane.sh" sweep "$REPO"
```

Keep the run directory. Run this step also when an earlier step stopped the run after lanes were created.

## Step 9: Present the result

Tell the user:

- The absolute path to `report.html`.
- The number of reproduced and unverified findings, with a one-line claim for each.
- If the report says the run did not finish, say that first, and say which stage did not run. Such a report is not a clean result. A run in which the reviewers raised no suspicions is finished, and the report says so in its own words.
- Anything the coverage section reports as not run or not reviewed.
- If `findings.json` has `"security_banner": true`, that the report contains a credential or data exposure finding and must not be posted publicly.

Do not offer a verdict on whether to ship. Do not publish, post or share the report.
