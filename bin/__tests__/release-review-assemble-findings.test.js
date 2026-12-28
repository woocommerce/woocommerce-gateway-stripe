const {
	assemble,
	settle,
	isTestPath,
} = require( '../release-review/assemble-findings' );

const TEST_PATCH =
	'diff --git a/client/x/__tests__/x.test.js b/client/x/__tests__/x.test.js\n+it()';
const holds = { result: 'holds', reason: '' };

const suspicion = ( id, overrides = {} ) => ( {
	id,
	area: 'classic-checkout',
	lens: 'coexistence',
	claim: `Claim ${ id }`,
	trigger: 'Another gateway selected',
	code_path: 'client/classic/upe/deferred-intent.js:229',
	introducing_pr: '#100',
	severity: 'high',
	class: 'breaks_other_gateway',
	...overrides,
} );

const reproduced = ( id, overrides = {} ) => ( {
	id,
	outcome: 'reproduced',
	rung: 'jest',
	command: 'npm run test:js -- some.test.js',
	failing_output: 'expected false to be true',
	control_kind: 'base',
	control_passed: true,
	head_fail_runs: 1,
	control_pass_runs: 1,
	revert: 'clean',
	reason: '',
	blocked_by: '',
	manual_check: '',
	...overrides,
} );

const input = ( overrides = {} ) => ( {
	base: {
		version: '11.3.0',
		base: '11.2.0',
		base_sha: 'b'.repeat( 40 ),
		head: 'release/11.3.0',
		head_sha: 'a'.repeat( 40 ),
		areas: [ { id: 'classic-checkout' }, { id: 'settings-admin' } ],
		ignored_files: [],
	},
	map: {
		areas: [
			{
				id: 'classic-checkout',
				lenses: [ 'coexistence', 'setting-combinations' ],
			},
			{ id: 'settings-admin', lenses: [] },
		],
	},
	hypotheses: [
		'classic-checkout--coexistence',
		'classic-checkout--setting-combinations',
	],
	suspicionsRaised: 5,
	triage: { kept: [], merged_duplicates: 1, dropped_below_bar: 2, capped: 0 },
	verdicts: {},
	challenges: {},
	patches: {},
	rungs: { browser: true },
	...overrides,
} );

describe( 'release-review assemble', () => {
	it( 'reports a reproduced finding that survived the challenge', () => {
		const findings = assemble(
			input( {
				triage: {
					kept: [ suspicion( 'S01' ) ],
					merged_duplicates: 0,
					dropped_below_bar: 0,
					capped: 0,
				},
				verdicts: { S01: reproduced( 'S01' ) },
				challenges: {
					S01: { result: 'holds', reason: 'Realistic setup' },
				},
				patches: { S01: { test: TEST_PATCH, fix: 'FIX PATCH' } },
			} )
		);

		expect( findings.reproduced ).toHaveLength( 1 );
		expect( findings.reproduced[ 0 ] ).toMatchObject( {
			id: 'S01',
			claim: 'Claim S01',
			rung: 'jest',
			revert: 'clean',
			test_patch: TEST_PATCH,
			fix_patch: 'FIX PATCH',
		} );
		expect( findings.unverified ).toEqual( [] );
	} );

	it.each( [
		[
			'the challenger knocked it down',
			reproduced( 'S01' ),
			{ result: 'artefact', reason: 'Mock invents the failure' },
			'refuted',
		],
		[
			'the challenge never completed',
			reproduced( 'S01' ),
			undefined,
			'unverified',
		],
		[
			'the control did not pass',
			reproduced( 'S01', { control_passed: false } ),
			holds,
			'unverified',
		],
		[
			'the verdict names no control',
			reproduced( 'S01', { control_kind: 'none' } ),
			holds,
			'unverified',
		],
		[
			'a browser test failed fewer than three times',
			reproduced( 'S01', {
				rung: 'browser',
				head_fail_runs: 2,
				control_pass_runs: 3,
			} ),
			holds,
			'unverified',
		],
		[
			'a browser control passed fewer than three times',
			reproduced( 'S01', {
				rung: 'browser',
				head_fail_runs: 3,
				control_pass_runs: 1,
			} ),
			holds,
			'unverified',
		],
		[
			'the verifier asked for a browser that never ran',
			reproduced( 'S01', { outcome: 'needs_browser' } ),
			undefined,
			'unverified',
		],
		[ 'there is no verdict at all', undefined, undefined, 'unverified' ],
	] )(
		'does not report a finding as reproduced when %s',
		( _name, verdict, challenge, bucket ) => {
			const findings = assemble(
				input( {
					triage: {
						kept: [ suspicion( 'S01' ) ],
						merged_duplicates: 0,
						dropped_below_bar: 0,
						capped: 0,
					},
					verdicts: verdict ? { S01: verdict } : {},
					challenges: challenge ? { S01: challenge } : {},
					patches: { S01: { test: TEST_PATCH, fix: '' } },
				} )
			);

			expect( findings.reproduced ).toEqual( [] );
			expect( findings.unverified ).toHaveLength(
				bucket === 'unverified' ? 1 : 0
			);
			expect(
				findings.counts.refuted + findings.counts.rejected_by_challenger
			).toBe( bucket === 'refuted' ? 1 : 0 );
		}
	);

	it( 'reports a browser reproduction that failed and passed its control three times each', () => {
		const findings = assemble(
			input( {
				triage: {
					kept: [ suspicion( 'S01' ) ],
					merged_duplicates: 0,
					dropped_below_bar: 0,
					capped: 0,
				},
				verdicts: {
					S01: reproduced( 'S01', {
						rung: 'browser',
						head_fail_runs: 3,
						control_pass_runs: 3,
					} ),
				},
				challenges: { S01: holds },
				patches: { S01: { test: TEST_PATCH, fix: '' } },
			} )
		);

		expect( findings.reproduced ).toHaveLength( 1 );
		expect( findings.unverified ).toEqual( [] );
	} );

	it( 'offers the test command as the manual check when a reproduction was not challenged', () => {
		const findings = assemble(
			input( {
				triage: {
					kept: [ suspicion( 'S01' ) ],
					merged_duplicates: 0,
					dropped_below_bar: 0,
					capped: 0,
				},
				verdicts: { S01: reproduced( 'S01' ) },
				patches: { S01: { test: TEST_PATCH, fix: '' } },
			} )
		);

		expect( findings.unverified[ 0 ].blocked_by ).toBe(
			'challenge did not complete'
		);
		expect( findings.unverified[ 0 ].manual_check ).toBe(
			'Apply the test patch at the head commit, then run: npm run test:js -- some.test.js'
		);
	} );

	it( 'shows at most three unverified items, critical first, and counts the rest', () => {
		const unverifiable = ( id ) => ( {
			id,
			outcome: 'unverifiable',
			blocked_by: 'needs an Apple Pay device',
			manual_check: 'Pay with Apple Pay',
		} );
		const kept = [
			suspicion( 'S01' ),
			suspicion( 'S02' ),
			suspicion( 'S03', { severity: 'critical', class: 'fatal' } ),
			suspicion( 'S04' ),
		];

		const findings = assemble(
			input( {
				triage: {
					kept,
					merged_duplicates: 0,
					dropped_below_bar: 0,
					capped: 0,
				},
				verdicts: {
					S01: unverifiable( 'S01' ),
					S02: unverifiable( 'S02' ),
					S03: unverifiable( 'S03' ),
					S04: unverifiable( 'S04' ),
				},
			} )
		);

		expect( findings.unverified.map( ( item ) => item.id ) ).toEqual( [
			'S03',
			'S01',
			'S02',
		] );
		expect( findings.counts.unverified_not_shown ).toBe( 1 );
	} );

	it( 'raises the security banner for a data exposure finding', () => {
		const findings = assemble(
			input( {
				triage: {
					kept: [
						suspicion( 'S01', {
							severity: 'critical',
							class: 'data_exposure',
						} ),
					],
					merged_duplicates: 0,
					dropped_below_bar: 0,
					capped: 0,
				},
				verdicts: {
					S01: {
						id: 'S01',
						outcome: 'unverifiable',
						blocked_by: 'x',
						manual_check: 'y',
					},
				},
			} )
		);

		expect( findings.security_banner ).toBe( true );
	} );

	it( 'reports coverage, including what did not run', () => {
		const findings = assemble(
			input( {
				hypotheses: [ 'classic-checkout--coexistence' ],
				triage: {
					kept: [ suspicion( 'S01' ), suspicion( 'S02' ) ],
					merged_duplicates: 1,
					dropped_below_bar: 2,
					capped: 3,
				},
				verdicts: {
					S01: {
						id: 'S01',
						outcome: 'unverifiable',
						blocked_by: 'attempt limit reached',
						manual_check: 'z',
					},
				},
				rungs: { browser: false },
			} )
		);

		expect( findings.coverage ).toEqual( {
			stages: { map: true, triage: true },
			nothing_raised: false,
			areas_reviewed: [ 'classic-checkout' ],
			not_reviewed: [
				'classic-checkout (setting-combinations)',
				'settings-admin (no lens assigned)',
			],
			files_outside_areas: [],
			reviewers_planned: 2,
			reviewers_expected: 2,
			reviewers_run: 1,
			suspicions_raised: 5,
			merged_duplicates: 1,
			dropped_below_bar: 2,
			capped: 3,
			unaccounted: -3,
			verifiers_not_finished: 1,
			verifiers_out_of_attempts: 1,
			rungs_unavailable: [ 'browser' ],
			base_control_unavailable: [],
			unreadable_files: 0,
			orphan_verdicts: 0,
		} );
	} );

	describe( 'evidence a reproduction needs', () => {
		const PROD_PATCH =
			'diff --git a/client/x/index.js b/client/x/index.js\n+fix';

		it.each( [
			[
				'a challenger that could not run the test',
				{},
				{ result: 'could_not_run', reason: 'container down' },
				TEST_PATCH,
				'challenger could not re-run the test',
			],
			[
				'a challenge in an unknown shape',
				{},
				{ holds: 'false' },
				TEST_PATCH,
				'challenger could not re-run the test',
			],
			[
				'a missing test patch',
				{},
				holds,
				'',
				'the reproduction test patch is missing',
			],
			[
				'a test patch that changes production code',
				{},
				holds,
				`${ TEST_PATCH }\n${ PROD_PATCH }`,
				'the reproduction test patch changes files that are not tests: client/x/index.js',
			],
			[
				'an empty command',
				{ command: '' },
				holds,
				TEST_PATCH,
				'no command to rerun the test was recorded',
			],
			[
				'an empty failing output',
				{ failing_output: ' ' },
				holds,
				TEST_PATCH,
				'no failing output was recorded',
			],
			[
				'no test runner',
				{ rung: 'none' },
				holds,
				TEST_PATCH,
				'the verdict names no test runner',
			],
			[
				'a control of an unknown kind',
				{ control_kind: 'other' },
				holds,
				TEST_PATCH,
				'control did not pass',
			],
		] )(
			'demotes a reproduction with %s',
			( _name, overrides, challenge, testPatch, blockedBy ) => {
				expect(
					settle(
						reproduced( 'S01', overrides ),
						challenge,
						testPatch
					)
				).toMatchObject( {
					bucket: 'unverified',
					blocked_by: blockedBy,
				} );
			}
		);

		it( 'accepts a reproduction with complete evidence', () => {
			expect( settle( reproduced( 'S01' ), holds, TEST_PATCH ) ).toEqual(
				{ bucket: 'reproduced' }
			);
		} );

		it( 'counts a verifier refutation and a challenger rejection apart', () => {
			expect( settle( { outcome: 'refuted' } ) ).toEqual( {
				bucket: 'refuted',
				by: 'verifier',
			} );
			expect(
				settle(
					reproduced( 'S01' ),
					{ result: 'artefact', reason: '' },
					TEST_PATCH
				)
			).toEqual( { bucket: 'refuted', by: 'challenger' } );

			const findings = assemble(
				input( {
					triage: {
						kept: [ suspicion( 'S01' ), suspicion( 'S02' ) ],
						merged_duplicates: 0,
						dropped_below_bar: 0,
						capped: 0,
					},
					verdicts: {
						S01: { id: 'S01', outcome: 'refuted' },
						S02: reproduced( 'S02' ),
					},
					challenges: { S02: { result: 'artefact', reason: '' } },
					patches: { S02: { test: TEST_PATCH, fix: '' } },
				} )
			);

			expect( findings.counts ).toMatchObject( {
				refuted: 1,
				rejected_by_challenger: 1,
			} );
		} );

		it.each( [
			[ 'client/x/__tests__/thing.js', true ],
			[ 'tests/phpunit/test-thing.php', true ],
			[ 'client/x/thing.test.js', true ],
			[ 'tests/e2e/tests/checkout.spec.ts', true ],
			[ 'client/x/thing.js', false ],
			[ 'includes/class-tests.php', false ],
		] )( 'treats %s as a test file: %s', ( file, expected ) => {
			expect( isTestPath( file ) ).toBe( expected );
		} );
	} );

	it( 'reports a run that stopped before triage as unfinished', () => {
		const findings = assemble( input( { triage: null } ) );

		expect( findings.coverage.stages ).toEqual( {
			map: true,
			triage: false,
		} );
		expect( findings.coverage.unaccounted ).toBe( 5 );
	} );

	it( 'counts suspicions that triage lost', () => {
		const findings = assemble(
			input( {
				triage: {
					kept: [ suspicion( 'S01' ) ],
					merged_duplicates: '1',
					dropped_below_bar: 'many',
					capped: 0,
				},
			} )
		);

		expect( findings.coverage ).toMatchObject( {
			merged_duplicates: 1,
			dropped_below_bar: 0,
			unaccounted: 3,
		} );
	} );

	it( 'counts kept suspicions beyond the verifier cap as capped', () => {
		const kept = Array.from( { length: 22 }, ( _, i ) =>
			suspicion( `S${ String( i + 1 ).padStart( 2, '0' ) }` )
		);
		const findings = assemble(
			input( {
				suspicionsRaised: 22,
				triage: {
					kept,
					merged_duplicates: 0,
					dropped_below_bar: 0,
					capped: 0,
				},
			} )
		);

		expect( findings.coverage.capped ).toBe( 2 );
		expect( findings.coverage.verifiers_not_finished ).toBe( 20 );
		expect( findings.coverage.unaccounted ).toBe( 0 );
	} );

	it( 'shows unverified items that failed at head first within a severity', () => {
		const findings = assemble(
			input( {
				triage: {
					kept: [ suspicion( 'S01' ), suspicion( 'S02' ) ],
					merged_duplicates: 0,
					dropped_below_bar: 0,
					capped: 0,
				},
				verdicts: {
					S01: {
						id: 'S01',
						outcome: 'unverifiable',
						blocked_by: 'x',
					},
					S02: reproduced( 'S02', { control_passed: false } ),
				},
			} )
		);

		expect( findings.unverified.map( ( item ) => item.id ) ).toEqual( [
			'S02',
			'S01',
		] );
	} );

	it( 'treats a run in which the reviewers raised nothing as finished', () => {
		const findings = assemble(
			input( { triage: null, suspicionsRaised: 0, verdicts: {} } )
		);

		expect( findings.coverage.stages ).toEqual( {
			map: true,
			triage: true,
		} );
		expect( findings.coverage.nothing_raised ).toBe( true );
		expect( findings.coverage.unaccounted ).toBe( 0 );
	} );

	it( 'does not treat a missing triage as finished when some reviewers did not run', () => {
		const findings = assemble(
			input( {
				triage: null,
				suspicionsRaised: 0,
				hypotheses: [ 'classic-checkout--coexistence' ],
				verdicts: {},
			} )
		);

		expect( findings.coverage.reviewers_expected ).toBe( 2 );
		expect( findings.coverage.stages.triage ).toBe( false );
		expect( findings.coverage.nothing_raised ).toBe( false );
	} );

	it( 'does not treat a missing triage as finished when no reviewer ran', () => {
		const findings = assemble(
			input( {
				triage: null,
				suspicionsRaised: 0,
				hypotheses: [],
				verdicts: {},
			} )
		);

		expect( findings.coverage.stages.triage ).toBe( false );
		expect( findings.coverage.nothing_raised ).toBe( false );
	} );

	it( 'names changed files outside every area that ship or change the build', () => {
		const base = input().base;
		const findings = assemble(
			input( {
				base: {
					...base,
					ignored_files: [
						'.github/workflows/build.yml',
						'changelog/fix-thing',
						'composer.json',
						'package.json',
						'tests/phpunit/test-x.php',
					],
				},
			} )
		);

		expect( findings.coverage.files_outside_areas ).toEqual( [
			'composer.json',
			'package.json',
		] );
	} );

	it( 'records a base control that was unavailable', () => {
		const findings = assemble(
			input( {
				rungs: {
					browser: true,
					base_control: { jest: false, phpunit: true },
				},
			} )
		);

		expect( findings.coverage.base_control_unavailable ).toEqual( [
			'jest',
		] );
	} );
} );
