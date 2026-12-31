/**
 * Drives the scripts through their entry points against a run directory on
 * disk, because the file names and layout one stage writes and the next reads
 * are only exercised there.
 */
const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );
const { spawnSync } = require( 'child_process' );
const assembleFindings = require( '../release-review/assemble-findings' );
const renderReport = require( '../release-review/render-report' );
const workflowArgs = require( '../release-review/workflow-args' );

const TEST_PATCH = [
	'diff --git a/client/x/__tests__/x.test.js b/client/x/__tests__/x.test.js',
	'new file mode 100644',
	'+it( "fails", () => {} );',
	'',
].join( '\n' );

const suspicion = ( id ) => ( {
	id,
	area: 'classic-checkout',
	lens: 'coexistence',
	claim: `Claim ${ id }`,
	trigger: 'Another gateway selected',
	code_path: 'client/classic/upe/deferred-intent.js:229',
	introducing_pr: '#100',
	severity: 'high',
	class: 'breaks_other_gateway',
} );

const verdict = ( id ) => ( {
	id,
	outcome: 'reproduced',
	rung: 'jest',
	command: 'bash lane.sh jest x.test.js',
	failing_output: 'expected true, received false',
	control_kind: 'base',
	control_passed: true,
	head_fail_runs: 1,
	control_pass_runs: 1,
	revert: 'clean',
	reason: '',
	blocked_by: '',
	manual_check: '',
} );

let runDir;

function write( file, content ) {
	const target = path.join( runDir, file );
	fs.mkdirSync( path.dirname( target ), { recursive: true } );
	fs.writeFileSync(
		target,
		typeof content === 'string'
			? content
			: JSON.stringify( content, null, 2 )
	);
}

function completeRun() {
	write( 'run.json', { head_sha: 'a'.repeat( 40 ), mode: 'release' } );
	write( 'map-base.json', {
		version: '11.3.0',
		repo: '/repo',
		base: '11.2.0',
		base_sha: 'b'.repeat( 40 ),
		head: 'release/11.3.0',
		head_sha: 'a'.repeat( 40 ),
		areas: [
			{
				id: 'classic-checkout',
				commits: [ { sha: 'c1', subject: 'x (#100)', pr: 100 } ],
				files: [ 'client/classic/upe/deferred-intent.js' ],
			},
		],
		ignored_file_changes: 0,
		ignored_files: [],
	} );
	write( 'map.json', {
		areas: [
			{
				id: 'classic-checkout',
				settings: [],
				payment_methods: [],
				lenses: [ 'coexistence' ],
				summary: '',
			},
		],
	} );
	write( 'hypotheses/classic-checkout--coexistence.json', {
		suspicions: [ suspicion( 'x' ), suspicion( 'y' ) ],
	} );
	write( 'triage.json', {
		kept: [ suspicion( 'S01' ), suspicion( 'S02' ) ],
		merged_duplicates: 0,
		dropped_below_bar: 0,
		capped: 0,
	} );
	write( 'rungs.json', { browser: false } );
	for ( const id of [ 'S01', 'S02' ] ) {
		write( `verdicts/${ id }.json`, verdict( id ) );
		write( `verdicts/${ id }.challenge.json`, {
			result: 'holds',
			reason: 'Survives every check',
		} );
		write( `patches/${ id }.test.patch`, TEST_PATCH );
		write( `patches/${ id }.fix.patch`, 'diff --git a/y b/y\n' );
	}
}

function report() {
	const findings = assembleFindings.main( [ `--run-dir=${ runDir }` ] );
	const html = renderReport.main( [ `--run-dir=${ runDir }` ] );
	return { findings, html };
}

function resumeArgs() {
	return workflowArgs.main( [
		`--run-dir=${ runDir }`,
		'--repo=/repo',
		'--skill-dir=/skill',
		'--lanes=/lanes/rr-lane-1',
	] );
}

beforeEach( () => {
	runDir = fs.mkdtempSync( path.join( os.tmpdir(), 'rr-run-' ) );
	completeRun();
} );

afterEach( () => {
	fs.rmSync( runDir, { recursive: true, force: true } );
} );

describe( 'release-review run directory', () => {
	it( 'reports a complete run and resumes it with nothing left to verify', () => {
		const { findings, html } = report();

		expect( findings.reproduced.map( ( item ) => item.id ) ).toEqual( [
			'S01',
			'S02',
		] );
		expect( findings.coverage ).toMatchObject( {
			stages: { map: true, triage: true },
			unaccounted: 0,
			unreadable_files: 0,
			orphan_verdicts: 0,
		} );
		expect( html ).toContain( '2 reproduced, 0 unverified.' );
		expect( fs.existsSync( path.join( runDir, 'report.html' ) ) ).toBe(
			true
		);
		expect( Object.keys( resumeArgs().resume.verdicts ) ).toEqual( [
			'S01',
			'S02',
		] );
	} );

	it( 'reports a run without triage as unfinished and refuses to resume it', () => {
		fs.rmSync( path.join( runDir, 'triage.json' ) );

		const { findings, html } = report();

		expect( findings.coverage.stages.triage ).toBe( false );
		expect( findings.coverage.orphan_verdicts ).toBe( 2 );
		expect( html ).toContain(
			'This run did not finish: the Triage stage did not run. 2 suspicions were raised and never triaged or verified.'
		);
		expect( html ).not.toContain( 'No critical or high severity' );
		expect( () => resumeArgs() ).toThrow(
			/cannot be matched to suspicions/
		);
	} );

	it( 'lists an unreadable verdict as unverified and verifies it again on resume', () => {
		write( 'verdicts/S02.json', '{ "id": "S0' );

		const { findings, html } = report();

		expect( findings.reproduced.map( ( item ) => item.id ) ).toEqual( [
			'S01',
		] );
		expect( findings.unverified ).toMatchObject( [
			{ id: 'S02', blocked_by: 'result file could not be read' },
		] );
		expect( findings.coverage.unreadable_files ).toBe( 1 );
		expect( html ).toContain( '1 result file could not be read' );
		expect( Object.keys( resumeArgs().resume.verdicts ) ).toEqual( [
			'S01',
		] );
	} );

	it( 'does not report a reproduction whose test patch is missing', () => {
		fs.rmSync( path.join( runDir, 'patches', 'S01.test.patch' ) );

		const { findings } = report();

		expect( findings.reproduced.map( ( item ) => item.id ) ).toEqual( [
			'S02',
		] );
		expect( findings.unverified ).toMatchObject( [
			{ id: 'S01', blocked_by: 'the reproduction test patch is missing' },
		] );
	} );

	it( 'stops with the file named when map-base.json is missing', () => {
		fs.rmSync( path.join( runDir, 'map-base.json' ) );

		expect( () => report() ).toThrow( /map-base\.json is missing/ );
		expect( () => resumeArgs() ).toThrow( /map-base\.json is missing/ );
	} );
} );

describe( 'release-review lane.sh', () => {
	it( 'refuses to reset a directory that is not a lane', () => {
		const notALane = fs.mkdtempSync( path.join( os.tmpdir(), 'rr-not-' ) );
		const result = spawnSync(
			'bash',
			[
				path.join( __dirname, '..', 'release-review', 'lane.sh' ),
				'reset',
				notALane,
				'abc',
			],
			{ encoding: 'utf8' }
		);
		fs.rmSync( notALane, { recursive: true, force: true } );

		expect( result.status ).toBe( 1 );
		expect( result.stderr ).toContain( 'not a lane' );
	} );
} );
