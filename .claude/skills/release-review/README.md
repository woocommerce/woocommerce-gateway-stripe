# Release review

A Claude Code skill that reviews a whole release branch for critical and high severity defects before it ships. Each finding is proven with a failing test, and the results go into a private HTML report.

It complements per-PR review (the AI code review workflow, CodeRabbit). It looks for defects that only show up across a release: setting combinations, interaction with other gateways, webhook ordering, and upgrades.

## Usage

Run it from a Claude Code session in this repository, after the release branch is cut:

```
/release-review 11.3.0
```

Options: `--base=<ref>`, `--head=<ref>`, `--repo=<path>`, `--lanes=<1-4>`, `--mode=backtest`. See `SKILL.md`.

A full run takes a few hours. Keeping the machine awake is up to you, not the agent: use `caffeinate -dims` on macOS, `systemd-inhibit` on Linux, or run it in a cloud session. If the session stops, run the same command again and it resumes.

## Requirements

- Docker running, with the shared database up (`npm run infra:up`). A development image built with `npm run up` makes lanes much faster to create; without one, each lane builds its own.
- Node matching the `.nvmrc` of the release under review, which can differ from the branch you run the skill from.
- Optional, for browser tests: `tests/e2e/config/local.env` with Stripe test-mode keys.

## How it works

```mermaid
flowchart LR
    A["Release branch"] --> B["Map"] --> C["Review"] --> D["Triage"] --> E["Verify"] --> F["Report"]
```

1. **Map:** splits the diff since the last release into areas.
2. **Review:** up to 15 agents read the areas through the lenses in `lenses/` and raise suspicions.
3. **Triage:** merges duplicates and keeps up to 20 critical or high severity suspicions.
4. **Verify:** for each suspicion, an agent writes a test in a lane (a worktree with its own WordPress container) that fails on the release and passes at the base release or with a fix. A second agent re-runs the test and tries to disprove it.
5. **Report:** lists only reproduced findings, plus at most three that could not be verified, along with what was and was not reviewed.

All state lives in `.claude/tmp/release-review/<version>/`. The report is `report.html` there.

## Rules

- Nothing is committed, pushed or posted. The repository is public, so don't share the report or its findings in public places.
- Stripe test-mode keys only.
- One release review per machine at a time.

## Files

| Path | Purpose |
| --- | --- |
| `SKILL.md` | Step-by-step instructions the session follows |
| `lenses/` | What each review lens looks for |
| `.claude/workflows/release-review.js` | The multi-agent workflow |
| `bin/release-review/` | Scripts: diff mapper, lanes, resume arguments, report |
