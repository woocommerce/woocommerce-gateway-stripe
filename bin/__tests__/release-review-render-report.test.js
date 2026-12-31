const { render } = require( '../release-review/render-report' );

const findings = ( overrides = {} ) => ( {
	version: '11.3.0',
	base: '11.2.0',
	base_sha: 'b'.repeat( 40 ),
	head: 'release/11.3.0',
	head_sha: 'a'.repeat( 40 ),
	security_banner: false,
	coverage: {
		stages: { map: true, triage: true },
		areas_reviewed: [ 'classic-checkout' ],
		not_reviewed: [],
		files_outside_areas: [],
		reviewers_planned: 2,
		reviewers_run: 2,
		suspicions_raised: 4,
		merged_duplicates: 0,
		dropped_below_bar: 3,
		capped: 0,
		verifiers_not_finished: 0,
		verifiers_out_of_attempts: 0,
		unaccounted: 0,
		rungs_unavailable: [],
		base_control_unavailable: [],
		unreadable_files: 0,
		orphan_verdicts: 0,
	},
	reproduced: [],
	unverified: [],
	counts: { refuted: 0, rejected_by_challenger: 0, unverified_not_shown: 0 },
	...overrides,
} );

const reproduced = {
	id: 'S01',
	area: 'classic-checkout',
	lens: 'coexistence',
	claim: 'Other gateways cannot submit the <Pay for Order> form',
	trigger: 'Another gateway selected',
	code_path: 'client/classic/upe/deferred-intent.js:229',
	introducing_pr: '#100',
	severity: 'high',
	class: 'breaks_other_gateway',
	rung: 'jest',
	command: 'npm run test:js -- some.test.js',
	failing_output: 'expected false to be true',
	control_kind: 'base',
	revert: 'clean',
	test_patch: 'diff --git a/x b/x\n+<script>alert(1)</script>',
	fix_patch: 'diff --git a/y b/y',
};

describe( 'release-review render', () => {
	it( 'states the version, the commit reviewed and the counts', () => {
		const html = render( findings( { reproduced: [ reproduced ] } ) );

		expect( html ).toContain( 'Release review: 11.3.0' );
		expect( html ).toContain( 'a'.repeat( 40 ) );
		expect( html ).toContain( '1 reproduced' );
		expect( html ).toContain( '0 unverified' );
	} );

	it( 'says so plainly when nothing was found, without calling the release clean', () => {
		const html = render( findings() );

		expect( html ).toContain(
			'No critical or high severity findings were reproduced.'
		);
		expect( html ).not.toMatch( /release is clean/i );
	} );

	it( 'escapes text taken from findings and patches', () => {
		const html = render( findings( { reproduced: [ reproduced ] } ) );

		expect( html ).toContain( '&lt;Pay for Order&gt;' );
		expect( html ).toContain( '&lt;script&gt;alert(1)&lt;/script&gt;' );
		expect( html ).not.toContain( '<script>alert(1)</script>' );
	} );

	it( 'embeds the test and fix patches in collapsible blocks', () => {
		const html = render( findings( { reproduced: [ reproduced ] } ) );

		expect( html ).toMatch(
			/<details>\s*<summary>Reproduction test<\/summary>/
		);
		expect( html ).toMatch(
			/<details>\s*<summary>Proposed fix<\/summary>/
		);
		expect( html ).toContain( 'Reverting #100 applies cleanly.' );
	} );

	it( 'shows the security banner only when asked to', () => {
		expect( render( findings() ) ).not.toContain(
			'Do not post this report publicly'
		);
		expect( render( findings( { security_banner: true } ) ) ).toContain(
			'Do not post this report publicly'
		);
	} );

	it( 'lists unverified items with the manual check', () => {
		const html = render(
			findings( {
				unverified: [
					{
						...reproduced,
						id: 'S02',
						blocked_by: 'needs an Apple Pay device',
						manual_check: 'Pay with Apple Pay on the product page',
					},
				],
			} )
		);

		expect( html ).toContain( 'needs an Apple Pay device' );
		expect( html ).toContain( 'Pay with Apple Pay on the product page' );
	} );

	it( 'reports what the run did not cover', () => {
		const html = render(
			findings( {
				coverage: {
					...findings().coverage,
					reviewers_planned: 5,
					reviewers_run: 3,
					capped: 2,
					verifiers_not_finished: 1,
					rungs_unavailable: [ 'browser' ],
				},
			} )
		);

		expect( html ).toContain( '3 of 5 reviewers ran' );
		expect( html ).toContain(
			'2 suspicions were left unexamined by the cap'
		);
		expect( html ).toContain( '1 verifier did not finish' );
		expect( html ).toContain( 'Browser reproduction was unavailable' );
	} );

	it( 'counts unverified items that are not shown', () => {
		const html = render(
			findings( {
				unverified: [
					{
						...reproduced,
						id: 'S02',
						blocked_by: 'x',
						manual_check: 'y',
					},
				],
				counts: {
					refuted: 0,
					rejected_by_challenger: 0,
					unverified_not_shown: 4,
				},
			} )
		);

		expect( html ).toContain( '0 reproduced, 5 unverified.' );
		expect( html ).toContain( 'Could not verify (1 of 5 shown)' );
		expect( html ).toContain(
			'4 further unverified items are in the run directory.'
		);
	} );

	it( 'names every unavailable rung', () => {
		const html = render(
			findings( {
				coverage: {
					...findings().coverage,
					rungs_unavailable: [ 'browser', 'phpunit' ],
				},
			} )
		);

		expect( html ).toContain( 'Browser reproduction was unavailable' );
		expect( html ).toContain( 'PHPUnit reproduction was unavailable' );
	} );

	it.each( [
		[ 'base', 'The same test passes on the base release.' ],
		[ 'fix', 'The test passes with the proposed fix applied' ],
		[ 'none', 'The control result was not recorded.' ],
	] )( 'describes a %s control', ( kind, text ) => {
		const html = render(
			findings( {
				reproduced: [ { ...reproduced, control_kind: kind } ],
			} )
		);

		expect( html ).toContain( text );
	} );

	it( 'is self-contained', () => {
		const html = render( findings( { reproduced: [ reproduced ] } ) );

		expect( html ).not.toMatch( /<link\b/ );
		expect( html ).not.toMatch( /<script\b/ );
		expect( html ).not.toMatch( /\bsrc=/ );
	} );

	describe( 'a run that did not finish', () => {
		const unfinished = ( stages ) =>
			findings( {
				coverage: {
					...findings().coverage,
					stages,
					suspicions_raised: 4,
					dropped_below_bar: 0,
					unaccounted: 4,
				},
			} );

		it( 'says so in the header and in place of the clean result', () => {
			const html = render( unfinished( { map: true, triage: false } ) );
			const sentence =
				'This run did not finish: the Triage stage did not run. 4 suspicions were raised and never triaged or verified.';

			expect( html.split( sentence ) ).toHaveLength( 3 );
			expect( html ).not.toContain( 'No critical or high severity' );
			expect( html ).not.toContain( '0 reproduced, 0 unverified' );
			expect( html ).not.toContain( 'Below the severity bar' );
		} );

		it( 'names both stages when the map did not run either', () => {
			expect(
				render( unfinished( { map: false, triage: false } ) )
			).toContain( 'the Map and Triage stages did not run' );
		} );
	} );

	it( 'says when triage counts do not add up', () => {
		const html = render(
			findings( {
				coverage: { ...findings().coverage, unaccounted: 2 },
			} )
		);

		expect( html ).toContain(
			"Triage's counts do not add up: 2 suspicions are unaccounted for."
		);
		expect( html ).not.toContain( 'did not finish' );
	} );

	it( 'names what was not reviewed and the files outside every area', () => {
		const files = Array.from(
			{ length: 12 },
			( _, i ) => `file-${ i }.php`
		);
		const html = render(
			findings( {
				coverage: {
					...findings().coverage,
					not_reviewed: [
						'upgrade (upgrade-compat)',
						'subscriptions (no lens assigned)',
					],
					files_outside_areas: files,
				},
			} )
		);

		expect( html ).toContain(
			'Not reviewed: upgrade (upgrade-compat), subscriptions (no lens assigned).'
		);
		expect( html ).toContain(
			'12 changed files are outside every area, so no reviewer looked at them: file-0.php'
		);
		expect( html ).toContain( 'file-9.php and 2 more.' );
		expect( html ).not.toContain( 'file-10.php' );
	} );

	it( 'reports unreadable files, orphan verdicts and challenger rejections', () => {
		const html = render(
			findings( {
				coverage: {
					...findings().coverage,
					unreadable_files: 1,
					orphan_verdicts: 2,
				},
				counts: {
					refuted: 1,
					rejected_by_challenger: 1,
					unverified_not_shown: 0,
				},
			} )
		);

		expect( html ).toContain(
			'1 result file could not be read and was treated as not run.'
		);
		expect( html ).toContain(
			'2 verdict files match no suspicion that triage kept'
		);
		expect( html ).toContain(
			'Refuted by the verifier: 1. Rejected by the challenger after a reproduction: 1.'
		);
	} );

	it( 'says when a base control was unavailable', () => {
		const html = render(
			findings( {
				coverage: {
					...findings().coverage,
					base_control_unavailable: [ 'jest' ],
				},
			} )
		);

		expect( html ).toContain(
			'No Jest test could pass at the base release in this run, so Jest suspicions in code that is not new could not be confirmed.'
		);
	} );

	it( 'says how many reviewers ran when a run stopped during the reviews', () => {
		const html = render(
			findings( {
				coverage: {
					...findings().coverage,
					stages: { map: true, triage: false },
					reviewers_planned: 31,
					reviewers_expected: 15,
					reviewers_run: 1,
					suspicions_raised: 0,
				},
			} )
		);

		expect( html ).toContain(
			'This run did not finish: the Triage stage did not run. Only 1 of 15 reviewers ran.'
		);
		expect( html ).not.toContain( 'raised no suspicions' );
	} );

	it( 'reports a run in which nothing was raised as finished', () => {
		const html = render(
			findings( {
				coverage: {
					...findings().coverage,
					suspicions_raised: 0,
					dropped_below_bar: 0,
					nothing_raised: true,
				},
			} )
		);

		expect( html ).toContain(
			'The reviewers raised no suspicions, so nothing went to triage or verification.'
		);
		expect( html ).not.toContain( 'This run did not finish' );
		expect( html ).not.toContain( 'Below the severity bar' );
	} );

	it( 'says how to run the test and when there is no fix', () => {
		const html = render(
			findings( { reproduced: [ { ...reproduced, fix_patch: '' } ] } )
		);

		expect( html ).toContain(
			'Apply the reproduction test patch at the head commit first, then run: npm run test:js -- some.test.js'
		);
		expect( html ).toContain(
			'No proposed fix was saved for this finding.'
		);
		expect( html ).not.toContain( '<summary>Proposed fix</summary>' );
	} );

	it( 'carries a privacy notice on every report', () => {
		expect( render( findings() ) ).toContain(
			'Private. Do not post this report or attach it anywhere.'
		);
	} );
} );
