export const meta = {
	name: 'release-review',
	description:
		'Review a release diff for critical and high severity defects and reproduce each one',
	whenToUse:
		'Started by the /release-review skill with prepared args. Not meant to be run directly.',
	phases: [
		{
			title: 'Map',
			detail: 'annotate each area with settings, payment methods and lenses',
		},
		{ title: 'Hypothesise', detail: 'one reviewer per area and lens' },
		{
			title: 'Triage',
			detail: 'merge duplicates, apply the severity bar, rank and cap',
		},
		{
			title: 'Verify',
			detail: 'reproduce each suspicion in a lane, then challenge it',
		},
	],
};

const A = args;
const LENSES = [
	'setting-combinations',
	'coexistence',
	'webhook-ordering',
	'upgrade-compat',
];
// Paths go into shell commands that agents copy, and a checkout path with a
// space or a quote in it must not split into two arguments.
const sh = ( value ) => `'${ String( value ).replace( /'/g, `'\\''` ) }'`;
const RANGE = `${ A.base_sha } ${ A.head_sha }`;
const LANE_SH = `bash ${ sh( `${ A.toolsDir }/lane.sh` ) }`;
// Every lane is a running WordPress container, so a run never uses more than
// four however many it is handed.
const LANES = ( A.lanes || [] ).slice( 0, 4 );
if ( ! LANES.length ) {
	throw new Error(
		'release-review needs at least one lane. Re-run the skill so that it creates them.'
	);
}
const READ_LANE = LANES[ 0 ].path;

const SEVERITY_BAR = `Severity bar. Only these classes count:
- critical / fatal: a PHP fatal or uncaught JavaScript error on plugin load, checkout, or the webhook path.
- critical / payment_order_mismatch: payment state and order state disagree, such as paid but pending, or marked paid without payment.
- critical / data_exposure: credentials or customer data exposed.
- high / checkout_failure: checkout or payment fails for a specific configuration or payment method.
- high / breaks_other_gateway: this plugin breaks another gateway's or plugin's flow.
Anything else, including display problems, log noise, admin-only cosmetics, missing tests and code quality, is below the bar and must not be reported.`;

const NETWORK_RULE =
	A.mode === 'backtest'
		? `\n\nBACKTEST RULE: this run measures what can be found from the code alone. Do not use gh, curl, wget, WebFetch, WebSearch or any other way of looking up information on the network. Do not run git fetch or git pull. Work only from the files and history in ${ A.repo }. A test that talks to Stripe in test mode is not a lookup and is allowed.`
		: '';

// Findings can describe unreleased security defects, and the repository under
// review is public.
const COMMON_RULES = `\n\nPost nothing anywhere: no GitHub comments, issues or pull requests, and no messages or posts on any other service. Your only outputs are your return value and the files these instructions name.${ NETWORK_RULE }`;

const laneRules = (
	lane
) => `- Work only in ${ lane.path } and ${ A.runDir }. Never modify ${ A.repo } itself.
- Never commit, push, or change branches other than through the reset command.
- Use only the Stripe test-mode keys already configured in the lane. Never use, look for or print a live key.`;

const persist = ( file ) =>
	`\n\nBefore you finish, write your result as JSON to ${ A.runDir }/${ file } with the Write tool. It must be exactly the object you return.`;

const SUSPICION_FIELDS = {
	claim: { type: 'string' },
	trigger: { type: 'string' },
	code_path: { type: 'string' },
	introducing_pr: { type: 'string' },
	severity: { type: 'string', enum: [ 'critical', 'high' ] },
	class: {
		type: 'string',
		enum: [
			'fatal',
			'payment_order_mismatch',
			'data_exposure',
			'checkout_failure',
			'breaks_other_gateway',
		],
	},
};
const SUSPICION_REQUIRED = [
	'claim',
	'trigger',
	'code_path',
	'introducing_pr',
	'severity',
	'class',
];

const MAP_SCHEMA = {
	type: 'object',
	properties: {
		areas: {
			type: 'array',
			items: {
				type: 'object',
				properties: {
					id: { type: 'string' },
					settings: { type: 'array', items: { type: 'string' } },
					payment_methods: {
						type: 'array',
						items: { type: 'string' },
					},
					lenses: {
						type: 'array',
						items: { type: 'string', enum: LENSES },
					},
					summary: { type: 'string' },
				},
				required: [
					'id',
					'settings',
					'payment_methods',
					'lenses',
					'summary',
				],
			},
		},
	},
	required: [ 'areas' ],
};

const HYPOTHESES_SCHEMA = {
	type: 'object',
	properties: {
		suspicions: {
			type: 'array',
			items: {
				type: 'object',
				properties: SUSPICION_FIELDS,
				required: SUSPICION_REQUIRED,
			},
		},
	},
	required: [ 'suspicions' ],
};

const TRIAGE_SCHEMA = {
	type: 'object',
	properties: {
		kept: {
			type: 'array',
			items: {
				type: 'object',
				properties: {
					id: { type: 'string' },
					area: { type: 'string' },
					lens: { type: 'string' },
					...SUSPICION_FIELDS,
				},
				required: [ 'id', 'area', 'lens', ...SUSPICION_REQUIRED ],
			},
		},
		merged_duplicates: { type: 'integer' },
		dropped_below_bar: { type: 'integer' },
		capped: { type: 'integer' },
	},
	required: [ 'kept', 'merged_duplicates', 'dropped_below_bar', 'capped' ],
};

const VERDICT_SCHEMA = {
	type: 'object',
	properties: {
		id: { type: 'string' },
		outcome: {
			type: 'string',
			enum: [ 'reproduced', 'refuted', 'unverifiable', 'needs_browser' ],
		},
		rung: {
			type: 'string',
			enum: [ 'jest', 'phpunit', 'browser', 'none' ],
		},
		command: { type: 'string' },
		failing_output: { type: 'string' },
		control_kind: { type: 'string', enum: [ 'base', 'fix', 'none' ] },
		control_passed: { type: 'boolean' },
		head_fail_runs: { type: 'integer' },
		control_pass_runs: { type: 'integer' },
		revert: {
			type: 'string',
			enum: [ 'clean', 'conflicts', 'not_checked' ],
		},
		reason: { type: 'string' },
		blocked_by: { type: 'string' },
		manual_check: { type: 'string' },
	},
	required: [
		'id',
		'outcome',
		'rung',
		'command',
		'failing_output',
		'control_kind',
		'control_passed',
		'head_fail_runs',
		'control_pass_runs',
		'revert',
		'reason',
		'blocked_by',
		'manual_check',
	],
};

const CHALLENGE_SCHEMA = {
	type: 'object',
	properties: {
		result: {
			type: 'string',
			enum: [ 'holds', 'artefact', 'could_not_run' ],
		},
		reason: { type: 'string' },
	},
	required: [ 'result', 'reason' ],
};

// Must match hasControl() in bin/release-review/lib.js, which this script
// cannot import.
const hasControl = ( verdict ) =>
	verdict.control_passed === true &&
	[ 'base', 'fix' ].includes( verdict.control_kind );

const mapPrompt =
	() => `You are mapping a release of the WooCommerce Stripe Gateway plugin so that reviewers can look for release-level defects.

The repository is ${ A.repo }. The release is the difference between base ${
		A.base_sha
	} and head ${
		A.head_sha
	}. The head commit is checked out at ${ READ_LANE }; read files there and do not modify anything.

${
	A.runDir
}/map-base.json lists the areas this release touches, with the commits and files in each. First read all four lens definitions in ${
		A.skillDir
	}/lenses/. Then, for each area in map-base.json:

1. Read its diff: git -C ${ sh( A.repo ) } diff ${ RANGE } -- <the area's files>
2. List the plugin settings, options and feature flags the changed code reads, directly or through helpers and script params.
3. List the payment methods the changed code treats specially or routes through a shared path.
4. Choose which lenses apply. Assign a lens only where the area's changes could plausibly produce that class of defect. An area that only changes copy, styles, icons or tests gets no lenses.
5. Write a two-sentence summary of what changed.

Return every area id from map-base.json exactly once. Lens ids are: ${ LENSES.join(
		', '
	) }.${ COMMON_RULES }${ persist( 'map.json' ) }`;

const hypothesisPrompt = (
	a
) => `You are reviewing one area of a WooCommerce Stripe Gateway release through one lens. You are looking for defects that would hurt merchants or shoppers. You are not reviewing code quality.

Area: ${ a.area }
Lens: ${ a.lens }

Read first:
- ${ A.skillDir }/lenses/${
	a.lens
}.md, which defines the defect class and how to look for it.
- The entry for "${ a.area }" in ${
	A.runDir
}/map.json (settings, payment methods, summary) and in ${
	A.runDir
}/map-base.json (commits and files).

Then read the area's diff with: git -C ${ sh(
	A.repo
) } diff ${ RANGE } -- <the area's files>
The head commit is checked out at ${ READ_LANE }. Read as much surrounding code there as you need, including callers and code in other areas. Do not modify anything.

Follow the lens's "How to look" steps against this diff. For each defect you can trace through the code to a concrete outcome, report a suspicion:
- claim: what breaks, in terms of what a shopper or merchant sees. Two sentences at most. The mechanism belongs in code_path, not here.
- trigger: the exact settings, payment method and checkout surface needed. Two sentences at most.
- code_path: file and line references at head with a few words on each step, enough for someone to follow the path.
- introducing_pr: the PR number as "#1234" from the commit subject in map-base.json, or the short commit sha if the commit has no PR number.
- severity and class, from the bar below.

${ SEVERITY_BAR }

Report at most six suspicions, strongest first. Report only what was introduced or exposed by this release's changes. If nothing meets the bar, return an empty list; that is a good answer and far better than a weak suspicion.${ COMMON_RULES }${ persist(
	`hypotheses/${ a.key }.json`
) }`;

const triagePrompt = (
	suspicions
) => `You are triaging suspicions raised by independent reviewers of a WooCommerce Stripe Gateway release. Verification is expensive, so only the strongest go forward.

Suspicions, as JSON:
${ JSON.stringify( suspicions, null, 2 ) }

Do this in order:
1. Merge suspicions that describe the same root cause. Keep the clearest wording and the more specific trigger. The claim and the trigger go into a report that people read under time pressure: shorten either one that runs past two sentences, without changing what it says. Count how many you removed as merged_duplicates.
2. Drop every suspicion that does not meet the bar below, or whose claim is not a concrete outcome for a shopper or merchant. Count them as dropped_below_bar.
3. Rank the rest: critical before high; then how likely the trigger is on real stores; then how many stores it would affect.
4. Keep the top ${ A.caps.verifiers }. Count the rest as capped.
5. Give the kept suspicions ids S01, S02, and so on, in rank order. Keep each one's area and lens.

${ SEVERITY_BAR }

You may read code at ${ READ_LANE } to settle whether two suspicions share a root cause. Do not modify anything.${ COMMON_RULES }${ persist(
	'triage.json'
) }`;

const verifyPrompt = ( s, lane, allowBrowser ) => {
	const L = sh( lane.path );
	const testPatch = sh( `${ A.runDir }/patches/${ s.id }.test.patch` );
	const fixPatch = sh( `${ A.runDir }/patches/${ s.id }.fix.patch` );
	return `You are verifying one suspected defect in a WooCommerce Stripe Gateway release. Your job is to reproduce it with a test or show that it is not real. Be sceptical: most suspicions are wrong.

Suspicion ${ s.id }, as JSON:
${ JSON.stringify( s, null, 2 ) }

Your lane is the git worktree at ${ lane.path }. You have exclusive use of it.
- Head (the release): ${ A.head_sha }
- Base (the previous release): ${ A.base_sha }

Commands:
- Reset the lane to a commit, discarding all changes: ${ LANE_SH } reset ${ L } <sha>
- Run Jest: ${ LANE_SH } jest ${ L } <test file>
- Run PHPUnit: ${ LANE_SH } phpunit ${ L } --filter <TestClassOrMethod>
- Run a Playwright spec: see the browser rung rule below.

Procedure:
1. Remove anything an earlier attempt at this suspicion left behind: rm -f ${ sh(
		`${ A.runDir }/verdicts/${ s.id }.json`
	) } ${ sh(
		`${ A.runDir }/verdicts/${ s.id }.challenge.json`
	) } ${ testPatch } ${ fixPatch }. Then reset the lane to head. Read the code path in the suspicion and decide whether the defect is real. If the code plainly does not behave as claimed, return outcome "refuted" with the reason.
2. Choose the cheapest rung that can demonstrate the defect: "jest" for client-side code, "phpunit" for backend code, "browser" only when the defect needs both sides or real Stripe responses.
3. Write one test that fails because of the defect. Follow the conventions of neighbouring tests in tests/phpunit/, the nearest __tests__ directory, or, for the browser rung, tests/e2e/tests/. The test must assert on an outcome a shopper or merchant would see: an order status, an error shown, a form submitted or blocked, a request sent. Do not assert on implementation details.
4. Run it. It must fail for the claimed reason. A setup error, a missing mock or a syntax error is not a reproduction.
5. Save the test as a patch, naming only the test files you wrote or changed: git -C ${ L } add -N -- <your test files> && git -C ${ L } diff -- <your test files> > ${ testPatch }
   The test patch must contain test files only: files under tests/ or a __tests__ directory, or named *.test.* or *.spec.*. A patch that touches any other file is rejected, and so is your reproduction. If you change the test later, save it again with the same command, naming the test files only, even when a fix is also in the lane.
6. Run the control:
   - If the code under test exists at base: reset the lane to base, apply the test patch with git -C ${ L } apply ${ testPatch }, and run the test. It must pass. control_kind is "base".
   - If the code is new in this release, so the test cannot run at base: reset to head, re-apply the test patch, write the smallest fix to the production code, and run the test. It must pass. control_kind is "fix".
7. A fix patch is required for every reproduction. If step 6 did not leave a fix in the lane, reset the lane to head, re-apply the test patch, write the smallest fix to the production code and confirm the test passes. In both cases, save only the production changes. A production file you created is left out of a diff until git knows about it, so first run git -C ${ L } add -N -- <any new production files>, then: git -C ${ L } diff -- <the production files you changed or created> > ${ fixPatch }
8. Check whether the introducing change reverts cleanly: find its commit sha in ${
		A.runDir
	}/map-base.json, reset the lane to head, run git -C ${ L } revert --no-commit <sha>. Exit code 0 means revert is "clean"; a conflict means "conflicts". If the suspicion names no single commit, use "not_checked".
9. Reset the lane to head before you finish, whatever the outcome.

Rules:
${ laneRules( lane ) }
- Never edit production code to make a test fail.
- Mock only at the Stripe API boundary. Do not mock the code under suspicion or its direct collaborators.
- Attempt limit: at most three distinct reproduction approaches and twelve test runs in total. If you reach it without a reproduction or a refutation, return outcome "unverifiable" with blocked_by starting with "attempt limit". The repeat runs the browser rung requires do not count towards the twelve.
${
	allowBrowser
		? `- Browser rung: this lane has the local E2E stack. Read tests/e2e/AGENTS.md first. Put the spec under tests/e2e/tests/ next to a similar existing spec and run it with ${ LANE_SH } npm ${ L } run test:e2e-run -- --project=<the project that spec belongs to> <spec path>. After any reset or client-side change, run ${ LANE_SH } npm ${ L } run build:webpack before running the spec. The spec must fail three times out of three, and the control must pass three times out of three.`
		: `- Browser rung: this lane has no browser. If the defect can only be shown in a browser, return outcome "needs_browser" and explain why in reason. Do not use this to avoid writing a Jest or PHPUnit test that would work.`
}

Outcomes:
- "reproduced": the test fails at head for the claimed reason and the control passed. Fill rung, command (the exact command to rerun the test from the lane), failing_output (the assertion failure, trimmed to the relevant lines), control_kind, control_passed, head_fail_runs (how many times you ran the finished test at head and it failed), control_pass_runs (how many times you ran the control and it passed) and revert.
- "refuted": the defect is not real. Put the reason in reason.
- "unverifiable": the defect may be real but you could not show it. Put what blocked you in blocked_by, and in manual_check give steps a person can do in about five minutes on a test store to confirm or dismiss it.
- "needs_browser": as described above.
Use empty strings, "none", false, 0 and "not_checked" for fields that do not apply.${ COMMON_RULES }${ persist(
		`verdicts/${ s.id }.json`
	) }`;
};

const challengePrompt = ( s, v, lane ) => {
	const L = sh( lane.path );
	const testPatch = sh( `${ A.runDir }/patches/${ s.id }.test.patch` );
	return `Another agent claims to have reproduced a defect in a WooCommerce Stripe Gateway release. Your job is to refute the claim. Assume the claim is wrong or invalid until the evidence convinces you that it is valid.

The suspicion, as JSON:
${ JSON.stringify( s, null, 2 ) }

The verdict, as JSON:
${ JSON.stringify( v, null, 2 ) }

The reproduction test is the patch at ${ A.runDir }/patches/${
		s.id
	}.test.patch. You have exclusive use of the git worktree at ${
		lane.path
	}. To run the test yourself: ${ LANE_SH } reset ${ L } ${
		A.head_sha
	}, then git -C ${ L } apply ${ testPatch }, then "${ v.command }".${
		v.rung === 'browser'
			? ` This is a browser test: after every reset, and after applying any patch that touches client code, run ${ LANE_SH } npm ${ L } run build:webpack before the spec, or it runs against a stale bundle.`
			: ''
	} Reset the lane to ${ A.head_sha } before you finish.

Rules:
${ laneRules( lane ) }
- Do not change the test patch, the fix patch or the verdict file.
- At most eight test runs.

Try to show the reproduction is an artefact. Check each of these:
1. Does the test patch change test files only? Every path in its "diff --git" lines must be under tests/ or a __tests__ directory, or be named *.test.* or *.spec.*. A test patch that changes production code can make the test fail by changing the code under test, so it proves nothing.
2. Could a real store reach the state the test sets up? Follow the real callers. A state no request can produce does not count.
3. Does a mock invent the failure? If the mocked value could not come from the real Stripe API or the real collaborator, the reproduction is invalid.
4. Does the test fail for the claimed reason, or for an unrelated one such as a setup problem?
5. Does the assertion describe an outcome a shopper or merchant would see?
6. Does the severity class hold? A real but minor problem dressed up as a checkout failure falls below the bar: return "artefact" and say that the severity does not hold.
7. Does the control pass when you run it? For control_kind "base": reset the lane to ${
		A.base_sha
	}, apply the test patch and run the test. For control_kind "fix": reset the lane to ${
		A.head_sha
	}, apply the test patch and ${ sh(
		`${ A.runDir }/patches/${ s.id }.fix.patch`
	) }, and run the test. The test must pass.

Return one result:
- "holds": the reproduction survives all seven checks.
- "artefact": you showed that it fails one of them. Say which check and why. A control whose assertions ran and failed belongs here.
- "could_not_run": a problem with the lane, its container or a patch that does not apply stopped you from running the test or the control, or the control stopped with a setup error before it reached its assertions, so you could not finish the checks. Say what stopped you. This is not evidence of an artefact; do not use "artefact" for it.${ COMMON_RULES }${ persist(
		`verdicts/${ s.id }.challenge.json`
	) }`;
};

// ---- Map ----
phase( 'Map' );
const map =
	A.resume.map ||
	( await agent( mapPrompt(), {
		label: 'map',
		phase: 'Map',
		schema: MAP_SCHEMA,
	} ) );
if ( ! map ) {
	throw new Error(
		'The Map stage did not finish. Re-run the skill to try again.'
	);
}

const commitCount = Object.fromEntries(
	A.areas.map( ( area ) => [ area.id, area.commits ] )
);
const unmapped = A.areas.filter(
	( area ) => ! map.areas.some( ( mapped ) => mapped.id === area.id )
);
if ( unmapped.length ) {
	log(
		`The map left out ${
			unmapped.length
		} areas, which will not be reviewed: ${ unmapped
			.map( ( area ) => area.id )
			.join( ', ' ) }.`
	);
}
// Keyed by output file name, so an area or lens the map lists twice cannot
// start two reviewers that write the same file, and an area the map invented
// is ignored.
const byKey = {};
for ( const area of map.areas ) {
	if ( ! ( area.id in commitCount ) ) {
		continue;
	}
	for ( const lens of area.lenses ) {
		byKey[ `${ area.id }--${ lens }` ] = {
			area: area.id,
			lens,
			key: `${ area.id }--${ lens }`,
		};
	}
}
// Every area gets its first lens before any area gets its second, so the cap
// cuts the extra lenses of large areas rather than the only reviewer of a
// small one. Areas are still taken largest first within each round.
const lensesByArea = {};
for ( const a of Object.values( byKey ) ) {
	( lensesByArea[ a.area ] = lensesByArea[ a.area ] || [] ).push( a );
}
const areaOrder = Object.keys( lensesByArea ).sort(
	( x, y ) => commitCount[ y ] - commitCount[ x ]
);
const assignments = [];
for (
	let round = 0;
	assignments.length < Object.keys( byKey ).length;
	round++
) {
	for ( const area of areaOrder ) {
		if ( lensesByArea[ area ][ round ] ) {
			assignments.push( lensesByArea[ area ][ round ] );
		}
	}
}
const planned = assignments.slice( 0, A.caps.reviewers );
if ( assignments.length > planned.length ) {
	log(
		`Reviewer cap reached: ${
			assignments.length - planned.length
		} area and lens pairs will not be reviewed: ${ assignments
			.slice( planned.length )
			.map( ( a ) => a.key )
			.join( ', ' ) }.`
	);
}

// ---- Hypothesise ----
phase( 'Hypothesise' );
// A barrier is needed here: triage merges duplicates across every reviewer.
const reviews = await parallel(
	planned.map( ( a ) => async () => {
		// Once triage exists its input is fixed: a reviewer that did not finish
		// before it is not run again, because nothing would read the result.
		const result =
			A.resume.hypotheses[ a.key ] ||
			( A.resume.triage
				? null
				: await agent( hypothesisPrompt( a ), {
						label: `review:${ a.key }`,
						phase: 'Hypothesise',
						schema: HYPOTHESES_SCHEMA,
					} ) );
		return result
			? result.suspicions.map( ( s ) => ( {
					...s,
					area: a.area,
					lens: a.lens,
				} ) )
			: null;
	} )
);
const suspicions = reviews.filter( Boolean ).flat();
if ( A.resume.triage ) {
	log( 'Triage finished in an earlier run, so reviewers are not run again.' );
} else {
	log(
		`${ suspicions.length } suspicions raised by ${
			reviews.filter( Boolean ).length
		} of ${ planned.length } reviewers.`
	);
	if ( planned.length > 0 && reviews.every( ( review ) => ! review ) ) {
		throw new Error(
			'Every reviewer failed, so nothing was reviewed. Re-run the skill to try again.'
		);
	}
	// Ending here as "nothing to verify" would pass off the reviewers that
	// failed as reviewers that found nothing.
	const failed = reviews.filter( ( review ) => ! review ).length;
	if ( suspicions.length === 0 && failed > 0 ) {
		throw new Error(
			`${ failed } of ${ planned.length } reviewers failed and the others raised nothing. Re-run the skill to try the failed reviewers again.`
		);
	}
}

// ---- Triage ----
phase( 'Triage' );
let triage = A.resume.triage;
if ( ! triage && suspicions.length === 0 ) {
	log( 'No suspicions were raised. Nothing to verify.' );
	return { suspicions: 0, kept: 0, verified: 0 };
}
if ( ! triage ) {
	triage = await agent( triagePrompt( suspicions ), {
		label: 'triage',
		phase: 'Triage',
		schema: TRIAGE_SCHEMA,
	} );
}
if ( ! triage ) {
	throw new Error(
		'The Triage stage did not finish. Re-run the skill to try again.'
	);
}
const kept = triage.kept.slice( 0, A.caps.verifiers );
if ( triage.kept.length > kept.length ) {
	log(
		`Triage kept ${ triage.kept.length } suspicions, over the cap of ${
			A.caps.verifiers
		}. The last ${ triage.kept.length - kept.length } are not verified.`
	);
}
log(
	`${ kept.length } suspicions go to verification; ${ triage.dropped_below_bar } were below the bar, ${ triage.capped } were capped.`
);

// ---- Verify ----
phase( 'Verify' );
const settled = new Set( Object.keys( A.resume.verdicts ) );
const queue = kept.filter( ( s ) => ! settled.has( s.id ) );
const browserLane = LANES.find( ( lane ) => lane.browser );
const deferred = [];
let verified = 0;

// A failed agent must not take the rest of its lane's work down with it. Its
// suspicion has no result file, so it runs again when the skill is re-run.
async function attempt( label, prompt, schema ) {
	try {
		return await agent( prompt, { label, phase: 'Verify', schema } );
	} catch ( error ) {
		log(
			`${ label } failed: ${
				error && error.message ? error.message : error
			}`
		);
		return null;
	}
}

async function verifyOne( s, lane ) {
	const verdict = await attempt(
		`verify:${ s.id }`,
		verifyPrompt( s, lane, Boolean( lane.browser ) ),
		VERDICT_SCHEMA
	);
	if ( ! verdict ) {
		return;
	}
	if (
		verdict.outcome === 'needs_browser' &&
		browserLane &&
		! lane.browser
	) {
		deferred.push( s );
		return;
	}
	if ( verdict.outcome === 'reproduced' ) {
		// assemble-findings.js discards a reproduction without a passing control
		// whatever a challenger says, so a challenge would be wasted on it.
		if ( ! hasControl( verdict ) ) {
			log(
				`${ s.id } was reported as reproduced without a passing control. It will be listed as unverified.`
			);
		} else if (
			! ( await attempt(
				`challenge:${ s.id }`,
				challengePrompt( s, verdict, lane ),
				CHALLENGE_SCHEMA
			) )
		) {
			return;
		}
	}
	verified++;
}

// Each lane takes the next suspicion when it is free and runs one verifier at
// a time, so the number of lanes is the concurrency limit and no two verifiers
// ever share a worktree.
const pending = [ ...queue ];
await parallel(
	LANES.map( ( lane ) => async () => {
		while ( pending.length ) {
			await verifyOne( pending.shift(), lane );
		}
	} )
);

// Only one lane has the E2E stack, and that stack supports one test runner at
// a time, so browser work from the other lanes waits and runs serially here.
if ( deferred.length ) {
	log( `${ deferred.length } suspicions need the browser lane.` );
}
for ( const s of deferred ) {
	await verifyOne( s, browserLane );
}

return { suspicions: suspicions.length, kept: kept.length, verified };
