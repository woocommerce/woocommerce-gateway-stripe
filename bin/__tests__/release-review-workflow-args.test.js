const { buildArgs } = require( '../release-review/workflow-args' );

const input = ( overrides = {} ) => ( {
	options: {
		repo: '/repo',
		runDir: '/run',
		skillDir: '/skill',
		toolsDir: '/tools',
		lanes: [ '/lanes/rr-lane-1', '/lanes/rr-lane-2' ],
		browserLane: '/lanes/rr-lane-1',
	},
	run: { head_sha: 'a'.repeat( 40 ), mode: 'release' },
	base: {
		version: '11.3.0',
		base_sha: 'b'.repeat( 40 ),
		areas: [
			{
				id: 'classic-checkout',
				commits: [ { sha: 'c1' }, { sha: 'c2' } ],
				files: [ 'client/classic/upe/index.js' ],
			},
		],
	},
	map: null,
	hypotheses: {},
	triage: null,
	verdicts: {},
	challenges: {},
	...overrides,
} );

const reproduced = ( overrides = {} ) => ( {
	outcome: 'reproduced',
	control_kind: 'base',
	control_passed: true,
	failing_output: 'a long assertion failure',
	...overrides,
} );

describe( 'release-review workflow args', () => {
	it( 'builds the arguments for a run that has no results yet', () => {
		expect( buildArgs( input() ) ).toEqual( {
			version: '11.3.0',
			repo: '/repo',
			base_sha: 'b'.repeat( 40 ),
			head_sha: 'a'.repeat( 40 ),
			runDir: '/run',
			skillDir: '/skill',
			toolsDir: '/tools',
			mode: 'release',
			areas: [ { id: 'classic-checkout', commits: 2 } ],
			lanes: [
				{ path: '/lanes/rr-lane-1', browser: true },
				{ path: '/lanes/rr-lane-2', browser: false },
			],
			caps: { reviewers: 15, verifiers: 20 },
			resume: { map: null, hypotheses: {}, triage: null, verdicts: {} },
		} );
	} );

	it.each( [
		[ 'a refuted verdict', { outcome: 'refuted' }, null, true, true ],
		[
			'an unverifiable verdict',
			{ outcome: 'unverifiable' },
			null,
			true,
			true,
		],
		[ 'a reproduction that held', reproduced(), 'holds', true, true ],
		[
			'a reproduction the challenger rejected',
			reproduced(),
			'artefact',
			true,
			true,
		],
		[
			'a reproduction the challenger could not run',
			reproduced(),
			'could_not_run',
			true,
			false,
		],
		[
			'a reproduction with a challenge in an old shape',
			reproduced(),
			'old',
			true,
			false,
		],
		[
			'a reproduction that was never challenged',
			reproduced(),
			null,
			true,
			false,
		],
		[
			'a reproduction without a control, which is never challenged',
			reproduced( { control_kind: 'none' } ),
			null,
			true,
			true,
		],
		[
			'a reproduction whose control failed, which is never challenged',
			reproduced( { control_passed: false } ),
			null,
			true,
			true,
		],
		[
			'a browser request when a browser lane exists',
			{ outcome: 'needs_browser' },
			null,
			true,
			false,
		],
		[
			'a browser request when no lane has a browser',
			{ outcome: 'needs_browser' },
			null,
			false,
			true,
		],
	] )(
		'decides whether %s is finished',
		( _name, verdict, challengeResult, browser, settled ) => {
			let challenge = null;
			if ( challengeResult === 'old' ) {
				challenge = { holds: true, reason: '' };
			} else if ( challengeResult ) {
				challenge = { result: challengeResult, reason: '' };
			}
			const base = input();
			const args = buildArgs(
				input( {
					options: {
						...base.options,
						browserLane: browser ? base.options.browserLane : '',
					},
					triage: { kept: [] },
					verdicts: { S01: verdict },
					challenges: challenge ? { S01: challenge } : {},
				} )
			);

			expect( args.resume.verdicts ).toEqual(
				settled ? { S01: { outcome: verdict.outcome } } : {}
			);
		}
	);

	it( 'passes hypotheses only until triage has read them', () => {
		const hypotheses = {
			'classic-checkout--coexistence': { suspicions: [] },
		};
		const triage = {
			kept: [],
			merged_duplicates: 0,
			dropped_below_bar: 0,
			capped: 0,
		};

		expect(
			buildArgs( input( { hypotheses } ) ).resume.hypotheses
		).toEqual( hypotheses );
		expect(
			buildArgs( input( { hypotheses, triage } ) ).resume
		).toMatchObject( { hypotheses: {}, triage } );
	} );

	it( 'marks no lane as the browser lane when there is none', () => {
		const base = input();
		const args = buildArgs(
			input( { options: { ...base.options, browserLane: '' } } )
		);

		expect( args.lanes.map( ( lane ) => lane.browser ) ).toEqual( [
			false,
			false,
		] );
	} );

	it.each( [
		[ 'there are no lanes', { lanes: [], browserLane: '' } ],
		[
			'the browser lane is not one of the lanes',
			{ browserLane: '/lanes/rr-lane-9' },
		],
	] )( 'refuses to build arguments when %s', ( _name, options ) => {
		const base = input();

		expect( () =>
			buildArgs( input( { options: { ...base.options, ...options } } ) )
		).toThrow();
	} );

	it( 'refuses to resume when verdicts exist but triage does not', () => {
		expect( () =>
			buildArgs(
				input( {
					triage: null,
					verdicts: {},
					verdictFiles: 1,
				} )
			)
		).toThrow( /cannot be matched to suspicions/ );
	} );
} );
