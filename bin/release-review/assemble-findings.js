#!/usr/bin/env node
const fs = require( 'fs' );
const path = require( 'path' );
const { CAPS, parseArgs, readJson, writeJson, hasControl } = require( './lib' );

const MAX_UNVERIFIED = 3;
const RUNGS = [ 'jest', 'phpunit', 'browser' ];

function isTestPath( file ) {
	return (
		file.includes( '/__tests__/' ) ||
		file.startsWith( '__tests__/' ) ||
		file.startsWith( 'tests/' ) ||
		/\.(test|spec)\.[^/]+$/.test( file )
	);
}

function patchPaths( patch ) {
	const paths = new Set();
	for ( const match of patch.matchAll( /^diff --git a\/(.+?) b\/(.+)$/gm ) ) {
		paths.add( match[ 1 ] );
		paths.add( match[ 2 ] );
	}
	return [ ...paths ];
}

function filled( value ) {
	return typeof value === 'string' && value.trim() !== '';
}

// Triage writes its counts itself, and a string or a missing value must not
// end up in the report's arithmetic or its HTML.
function count( value ) {
	const number = Number( value );
	return Number.isFinite( number ) ? number : 0;
}

// A test that fails is not enough on its own. The report promises that every
// reproduced finding had a passing control and survived an independent
// challenge, with the evidence on disk to show for it, so anything short of
// that is downgraded here rather than trusted from the verifier's own verdict.
function settle( verdict, challenge, testPatch = '' ) {
	if ( ! verdict ) {
		return {
			bucket: 'unverified',
			blocked_by: 'verifier did not finish',
			manual_check: '',
		};
	}
	if ( verdict.outcome === 'refuted' ) {
		return { bucket: 'refuted', by: 'verifier' };
	}
	if ( verdict.outcome === 'needs_browser' ) {
		return {
			bucket: 'unverified',
			blocked_by: 'browser rung unavailable',
			manual_check: verdict.manual_check || '',
		};
	}
	if ( verdict.outcome === 'reproduced' ) {
		const rerun = filled( verdict.command )
			? `Apply the test patch at the head commit, then run: ${ verdict.command }`
			: '';
		const blocked = ( reason ) => ( {
			bucket: 'unverified',
			blocked_by: reason,
			manual_check: rerun,
		} );

		if ( ! hasControl( verdict ) ) {
			return blocked( 'control did not pass' );
		}
		if ( ! RUNGS.includes( verdict.rung ) ) {
			return blocked( 'the verdict names no test runner' );
		}
		if ( ! filled( verdict.command ) ) {
			return blocked( 'no command to rerun the test was recorded' );
		}
		if ( ! filled( verdict.failing_output ) ) {
			return blocked( 'no failing output was recorded' );
		}
		const paths = patchPaths( testPatch || '' );
		if ( paths.length === 0 ) {
			return blocked( 'the reproduction test patch is missing' );
		}
		// A patch that also changes production code could make the test fail
		// by changing the code under test, so it proves nothing about head.
		const notTests = paths.filter( ( file ) => ! isTestPath( file ) );
		if ( notTests.length > 0 ) {
			return blocked(
				`the reproduction test patch changes files that are not tests: ${ notTests.join(
					', '
				) }`
			);
		}
		// A browser test can pass or fail by chance, so a single run in each
		// direction is not evidence.
		if (
			verdict.rung === 'browser' &&
			! ( verdict.head_fail_runs >= 3 && verdict.control_pass_runs >= 3 )
		) {
			return blocked( 'browser test was not repeated three times' );
		}
		if ( ! challenge ) {
			return blocked( 'challenge did not complete' );
		}
		if ( challenge.result === 'artefact' ) {
			return { bucket: 'refuted', by: 'challenger' };
		}
		// A challenger that could not run the test has shown nothing either
		// way, and an unexpected value is treated the same: only an explicit
		// "holds" lets a finding through.
		if ( challenge.result !== 'holds' ) {
			return blocked( 'challenger could not re-run the test' );
		}
		return { bucket: 'reproduced' };
	}
	return {
		bucket: 'unverified',
		blocked_by: verdict.blocked_by || 'not stated',
		manual_check: verdict.manual_check || '',
	};
}

function summarise( suspicion ) {
	return {
		id: suspicion.id,
		area: suspicion.area,
		lens: suspicion.lens,
		claim: suspicion.claim,
		trigger: suspicion.trigger,
		code_path: suspicion.code_path,
		introducing_pr: suspicion.introducing_pr,
		severity: suspicion.severity,
		class: suspicion.class,
	};
}

function criticalFirst( a, b ) {
	return (
		( a.severity === 'critical' ? 0 : 1 ) -
		( b.severity === 'critical' ? 0 : 1 )
	);
}

// Which area and lens pairs the map asked for. The workflow ignores areas the
// map invented, so they are not counted as planned here either.
function plannedPairs( map, baseAreaIds ) {
	const pairs = [];
	const seen = new Set();
	for ( const area of map.areas ) {
		if ( ! area || ! baseAreaIds.includes( area.id ) ) {
			continue;
		}
		for ( const lens of Array.isArray( area.lenses ) ? area.lenses : [] ) {
			const key = `${ area.id }--${ lens }`;
			if ( ! seen.has( key ) ) {
				seen.add( key );
				pairs.push( { key, area: area.id, lens } );
			}
		}
	}
	return pairs;
}

// Changed files that belong to no area but still reach a store or change the
// build. Repository tooling, documentation and CI files are left out: they
// would bury these in the one line the report has room for.
function shipsOrBuilds( file ) {
	return (
		/^(assets|languages|templates)\//.test( file ) ||
		/^[^/]+\.php$/.test( file ) ||
		[
			'readme.txt',
			'package.json',
			'package-lock.json',
			'composer.json',
			'composer.lock',
			'webpack.config.js',
		].includes( file )
	);
}

function assemble( input ) {
	const { base, verdicts, challenges, patches } = input;
	const rungs = input.rungs || {};
	const unreadableVerdicts = input.unreadableVerdicts || [];
	const hypotheses = input.hypotheses || [];
	const map =
		input.map && Array.isArray( input.map.areas ) ? input.map : null;
	const triage =
		input.triage && Array.isArray( input.triage.kept )
			? input.triage
			: null;

	const kept = ( triage ? triage.kept : [] ).filter(
		( suspicion ) => suspicion && typeof suspicion === 'object'
	);
	// The workflow verifies only the first suspicions up to the cap, so the
	// rest were left out by the cap, not by a verifier that failed.
	const verifiable = kept.slice( 0, CAPS.verifiers );
	const capped =
		( triage ? count( triage.capped ) : 0 ) +
		( kept.length - verifiable.length );

	const reproduced = [];
	const unverified = [];
	let refuted = 0;
	let rejectedByChallenger = 0;

	for ( const suspicion of verifiable ) {
		const verdict = verdicts[ suspicion.id ];
		const patch = patches[ suspicion.id ] || {};
		const settled = unreadableVerdicts.includes( suspicion.id )
			? {
					bucket: 'unverified',
					blocked_by: 'result file could not be read',
					manual_check: '',
			  }
			: settle( verdict, challenges[ suspicion.id ], patch.test );

		if ( settled.bucket === 'refuted' ) {
			if ( settled.by === 'challenger' ) {
				rejectedByChallenger++;
			} else {
				refuted++;
			}
		} else if ( settled.bucket === 'reproduced' ) {
			reproduced.push( {
				...summarise( suspicion ),
				rung: verdict.rung,
				command: verdict.command,
				failing_output: verdict.failing_output,
				control_kind: verdict.control_kind,
				revert: verdict.revert,
				test_patch: patch.test || '',
				fix_patch: patch.fix || '',
			} );
		} else {
			unverified.push( {
				...summarise( suspicion ),
				blocked_by: settled.blocked_by,
				manual_check: settled.manual_check,
			} );
		}
	}

	// A suspicion that already failed at head and lacks only part of its
	// evidence is closer to a real defect than one nobody could test, so it
	// is shown first within its severity. Array.prototype.sort is stable, so
	// triage order is kept otherwise.
	const evidence = ( item ) =>
		verdicts[ item.id ] && verdicts[ item.id ].outcome === 'reproduced'
			? 0
			: 1;
	reproduced.sort( criticalFirst );
	unverified.sort(
		( a, b ) => criticalFirst( a, b ) || evidence( a ) - evidence( b )
	);
	const shown = unverified.slice( 0, MAX_UNVERIFIED );

	const baseAreaIds = base.areas.map( ( area ) => area.id );
	const planned = map ? plannedPairs( map, baseAreaIds ) : [];
	const notReviewed = planned
		.filter( ( pair ) => ! hypotheses.includes( pair.key ) )
		.map( ( pair ) => `${ pair.area } (${ pair.lens })` );
	for ( const id of baseAreaIds ) {
		if ( ! planned.some( ( pair ) => pair.area === id ) ) {
			notReviewed.push( `${ id } (no lens assigned)` );
		}
	}
	const reviewedAreas = new Set(
		hypotheses.map( ( key ) => key.split( '--' )[ 0 ] )
	);

	const suspicionsRaised = count( input.suspicionsRaised );
	// The workflow skips triage when the reviewers raised nothing, so a
	// missing triage file is then the normal end of a run, not a failure.
	// That only holds when every reviewer the cap allows has run: reviewers
	// that failed, for example on a usage limit, have found nothing either.
	const reviewersExpected = Math.min( planned.length, CAPS.reviewers );
	const nothingRaised =
		Boolean( map ) &&
		! triage &&
		suspicionsRaised === 0 &&
		hypotheses.length > 0 &&
		hypotheses.length >= reviewersExpected;
	const mergedDuplicates = triage ? count( triage.merged_duplicates ) : 0;
	const droppedBelowBar = triage ? count( triage.dropped_below_bar ) : 0;
	const verifiedIds = verifiable.map( ( suspicion ) => suspicion.id );

	return {
		version: base.version,
		base: base.base,
		base_sha: base.base_sha,
		head: base.head,
		head_sha: base.head_sha,
		security_banner: [ ...reproduced, ...shown ].some(
			( finding ) => finding.class === 'data_exposure'
		),
		coverage: {
			stages: {
				map: Boolean( map ),
				triage: Boolean( triage ) || nothingRaised,
			},
			nothing_raised: nothingRaised,
			areas_reviewed: [
				...baseAreaIds.filter( ( id ) => reviewedAreas.has( id ) ),
				...[ ...reviewedAreas ].filter(
					( id ) => ! baseAreaIds.includes( id )
				),
			],
			not_reviewed: notReviewed,
			files_outside_areas: ( base.ignored_files || [] ).filter(
				( file ) => ! isTestPath( file ) && shipsOrBuilds( file )
			),
			reviewers_planned: planned.length,
			reviewers_expected: reviewersExpected,
			reviewers_run: hypotheses.length,
			suspicions_raised: suspicionsRaised,
			merged_duplicates: mergedDuplicates,
			dropped_below_bar: droppedBelowBar,
			capped,
			// Every suspicion the reviewers raised should end up in exactly
			// one of triage's counts. A difference means triage lost some, or
			// never ran.
			unaccounted:
				suspicionsRaised -
				mergedDuplicates -
				droppedBelowBar -
				capped -
				verifiable.length,
			verifiers_not_finished: verifiable.filter(
				( suspicion ) =>
					! verdicts[ suspicion.id ] &&
					! unreadableVerdicts.includes( suspicion.id )
			).length,
			verifiers_out_of_attempts: Object.values( verdicts ).filter(
				( verdict ) =>
					String( verdict.blocked_by || '' ).startsWith(
						'attempt limit'
					)
			).length,
			rungs_unavailable: rungs.browser ? [] : [ 'browser' ],
			base_control_unavailable: rungs.base_control
				? [ 'jest', 'phpunit' ].filter(
						( rung ) => rungs.base_control[ rung ] === false
				  )
				: [],
			unreadable_files: count( input.unreadableFiles ),
			orphan_verdicts: ( input.verdictIds || [] ).filter(
				( id ) => ! verifiedIds.includes( id )
			).length,
		},
		reproduced,
		unverified: shown,
		counts: {
			refuted,
			rejected_by_challenger: rejectedByChallenger,
			unverified_not_shown: unverified.length - shown.length,
		},
	};
}

function readText( file ) {
	return fs.existsSync( file ) ? fs.readFileSync( file, 'utf8' ) : '';
}

function listJson( dir ) {
	if ( ! fs.existsSync( dir ) ) {
		return [];
	}
	return fs
		.readdirSync( dir )
		.filter( ( file ) => file.endsWith( '.json' ) )
		.sort();
}

function isObject( value ) {
	return Boolean( value ) && typeof value === 'object';
}

function main( argv ) {
	const runDir = parseArgs( argv )[ 'run-dir' ];
	if ( ! runDir ) {
		throw new Error( 'Missing --run-dir' );
	}

	// Without the base map there is no version, commit or area list to report
	// against, so this is the one file whose absence stops the report.
	const baseFile = path.join( runDir, 'map-base.json' );
	const base = readJson( baseFile );
	if ( ! isObject( base ) || ! Array.isArray( base.areas ) ) {
		throw new Error(
			`${ baseFile } is missing or has no areas. Map the release before assembling findings.`
		);
	}

	// One bad file must not cost the release lead the whole report. Anything
	// unreadable is treated as not having run, and counted so the report
	// says so.
	let unreadableFiles = 0;
	const tryRead = ( file, isValid = isObject ) => {
		try {
			const value = readJson( file );
			if ( value === null && ! fs.existsSync( file ) ) {
				return { value: null, unreadable: false };
			}
			if ( isValid( value ) ) {
				return { value, unreadable: false };
			}
		} catch ( error ) {
			// Counted below.
		}
		unreadableFiles++;
		return { value: null, unreadable: true };
	};

	const map = tryRead(
		path.join( runDir, 'map.json' ),
		( value ) => isObject( value ) && Array.isArray( value.areas )
	).value;
	const triage = tryRead(
		path.join( runDir, 'triage.json' ),
		( value ) => isObject( value ) && Array.isArray( value.kept )
	).value;

	const hypotheses = [];
	let suspicionsRaised = 0;
	for ( const file of listJson( path.join( runDir, 'hypotheses' ) ) ) {
		const hypothesis = tryRead(
			path.join( runDir, 'hypotheses', file ),
			( value ) => isObject( value ) && Array.isArray( value.suspicions )
		).value;
		if ( hypothesis ) {
			hypotheses.push( path.basename( file, '.json' ) );
			suspicionsRaised += hypothesis.suspicions.length;
		}
	}

	const verdictIds = listJson( path.join( runDir, 'verdicts' ) )
		.filter( ( file ) => ! file.endsWith( '.challenge.json' ) )
		.map( ( file ) => path.basename( file, '.json' ) );

	const verdicts = {};
	const unreadableVerdicts = [];
	const challenges = {};
	const patches = {};
	const keptForVerification = ( triage ? triage.kept : [] )
		.filter( isObject )
		.slice( 0, CAPS.verifiers );
	for ( const suspicion of keptForVerification ) {
		const id = suspicion.id;
		const verdict = tryRead(
			path.join( runDir, 'verdicts', `${ id }.json` )
		);
		if ( verdict.unreadable ) {
			unreadableVerdicts.push( id );
		} else if ( verdict.value ) {
			verdicts[ id ] = verdict.value;
		}
		const challenge = tryRead(
			path.join( runDir, 'verdicts', `${ id }.challenge.json` )
		);
		if ( challenge.unreadable ) {
			challenges[ id ] = { result: 'could_not_run', reason: '' };
		} else if ( challenge.value ) {
			challenges[ id ] = challenge.value;
		}
		patches[ id ] = {
			test: readText(
				path.join( runDir, 'patches', `${ id }.test.patch` )
			),
			fix: readText(
				path.join( runDir, 'patches', `${ id }.fix.patch` )
			),
		};
	}

	const rungs = tryRead( path.join( runDir, 'rungs.json' ) ).value || {
		browser: false,
	};

	const findings = assemble( {
		base,
		map,
		hypotheses,
		suspicionsRaised,
		triage,
		verdicts,
		unreadableVerdicts,
		verdictIds,
		challenges,
		patches,
		rungs,
		unreadableFiles,
	} );
	writeJson( path.join( runDir, 'findings.json' ), findings );
	return findings;
}

if ( require.main === module ) {
	main( process.argv.slice( 2 ) );
}

module.exports = { assemble, settle, isTestPath, main };
